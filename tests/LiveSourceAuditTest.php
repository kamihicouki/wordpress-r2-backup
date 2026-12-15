<?php
declare(strict_types=1);
namespace WordPressR2Backup\Tests;

use PHPUnit\Framework\TestCase;
use WordPressR2Backup\LiveSourceAudit;
use WordPressR2Backup\PrivacyPolicy;
use WordPressR2Backup\SourceRoots;

final class LiveSourceAuditTest extends TestCase
{
    protected function tearDown(): void { Fixture::cleanup(); }

    public function testInspectStepFindsAllCaptureBlockersAcrossBoundedSlicesWithoutLeakingAbsolutePaths(): void
    {
        $base = Fixture::temp();
        $site = $base . '/public_html/rfw';
        mkdir($site, 0700, true);
        Fixture::write($site, 'wp-config.php', "<?php\n");
        Fixture::write($site, 'wp-includes/version.php', "<?php\n");
        Fixture::write($site, 'wp-content/plugins/good/plugin.php', "<?php\n");
        Fixture::write($site, 'wp-content/plugins/good/db-dropin.php', "<?php\n");
        symlink('plugins/good/db-dropin.php', $site . '/wp-content/db.php');

        // 1. Unsafe colon paths (exact refun.jp pattern)
        Fixture::write($site, 'wp-content/plugins/simple-content-search/.agent/workflows/conductor:newTrack.md', "# workflow\n");
        Fixture::write($site, 'wp-content/plugins/simple-content-search/.claude/commands/conductor:status.md', "# command\n");

        // 2. Symlink escaping source root
        Fixture::write($base, 'outside-secret.txt', "outside\n");
        mkdir($site . '/wp-content/uploads', 0700, true);
        symlink('../../../outside-secret.txt', $site . '/wp-content/uploads/escape-link');

        // 3. Hard-linked regular files
        Fixture::write($site, 'wp-content/plugins/good/hardlink-a.txt', "shared\n");
        link($site . '/wp-content/plugins/good/hardlink-a.txt', $site . '/wp-content/plugins/good/hardlink-b.txt');

        // 4. Special mode (sticky bit 01000)
        Fixture::write($site, 'wp-content/plugins/good/sticky.txt', "mode\n");
        chmod($site . '/wp-content/plugins/good/sticky.txt', 01644);
        $hasSticky = ((lstat($site . '/wp-content/plugins/good/sticky.txt')['mode'] ?? 0) & 07000) !== 0;

        // 5. Included age secret identity
        $keys = Fixture::keys(1);
        $secretLine = '';
        foreach (explode("\n", (string) file_get_contents($keys[0]['identity'])) as $line) {
            if (strpos($line, 'AGE-SECRET-KEY-1') === 0) { $secretLine = trim($line); break; }
        }
        self::assertNotSame('', $secretLine);
        Fixture::write($site, 'wp-content/uploads/leaked-key.txt', $secretLine . "\n");

        // 6. Excluded directory containing a colon filename must not be descended into
        Fixture::write($site, 'wp-content/cache/ignored:colon.txt', "cached\n");

        $roots = SourceRoots::fromWordPress($site);
        $policy = new PrivacyPolicy([
            'version' => 2,
            'preset' => 'custom',
            'paths' => ['wp-content/cache' => 'exclude'],
        ]);

        $state = LiveSourceAudit::initialState(str_repeat('a', 32));
        $steps = 0;
        while (!$state['done']) {
            LiveSourceAudit::inspectStep($roots, $policy, $state, 2, 10.0);
            self::assertLessThan(100, ++$steps, 'bounded slices must terminate cleanly');
        }

        self::assertGreaterThan(5, $steps, 'small entry budget must exercise multi-step stack resumption');
        self::assertTrue($state['done']);
        self::assertSame(2, $state['byReason']['capture_unsafe_path'] ?? 0);
        self::assertSame(1, $state['byReason']['capture_unsafe_symlink'] ?? 0);
        self::assertSame(2, $state['byReason']['capture_hardlink'] ?? 0);
        if ($hasSticky) {
            self::assertSame(1, $state['byReason']['capture_special_entry'] ?? 0);
        }
        self::assertSame(1, $state['byReason']['capture_private_key_in_source'] ?? 0);

        $samplePaths = array_column($state['samples'], 'path');
        self::assertContains('wp-content/plugins/simple-content-search/.agent/workflows/conductor:newTrack.md', $samplePaths);
        self::assertContains('wp-content/plugins/simple-content-search/.claude/commands/conductor:status.md', $samplePaths);
        self::assertContains('wp-content/uploads/escape-link', $samplePaths);
        self::assertContains('wp-content/uploads/leaked-key.txt', $samplePaths);
        self::assertNotContains('wp-content/db.php', $samplePaths);
        self::assertNotContains('wp-content/cache/ignored:colon.txt', $samplePaths);

        $lines = implode("\n", LiveSourceAudit::lines($state));
        self::assertStringContainsString('警告：バックアップを取得できない原因が', $lines);
        self::assertStringContainsString('使用できない文字を含むパス（2 件）', $lines);
        self::assertStringContainsString('conductor:newTrack.md', $lines);
        self::assertStringNotContainsString($base, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::assertStringNotContainsString($base, $lines);
    }

    public function testCleanWordPressTreeCompletesWithZeroBlockers(): void
    {
        $site = Fixture::temp() . '/wp';
        mkdir($site, 0700, true);
        Fixture::write($site, 'index.php', "<?php\n");
        Fixture::write($site, 'wp-content/plugins/query-monitor/wp-content/db.php', "<?php\n");
        symlink('plugins/query-monitor/wp-content/db.php', $site . '/wp-content/db.php');

        $roots = SourceRoots::fromWordPress($site);
        $policy = new PrivacyPolicy(['version' => 2, 'preset' => 'full']);
        $state = LiveSourceAudit::initialState(str_repeat('b', 32));
        LiveSourceAudit::inspectStep($roots, $policy, $state, 1000, 5.0);

        self::assertTrue($state['done']);
        self::assertSame(0, $state['counts']['blockersTotal']);
        self::assertSame([], $state['byReason']);
        self::assertSame([], $state['samples']);
        self::assertStringContainsString('バックアップを妨げるファイルやリンクは見つかりませんでした', implode("\n", LiveSourceAudit::lines($state)));
    }

    public function testStepEnforcesUserIsolationRunTokenBusyGuardAndRestartSafety(): void
    {
        $result = $this->runScript(<<<'PHP'
$calls = 0;
$audit = new LiveSourceAudit(static function (array &$state) use (&$calls): void {
    ++$calls;
    $state['counts']['entriesChecked'] += 50;
    $state['counts']['selectedEntries'] += 45;
    $state['counts']['excludedEntries'] += 5;
    if ($calls === 1) {
        LiveSourceAudit::recordBlocker($state, 'capture_unsafe_path', 'wp-content/plugins/demo/conductor:newTrack.md');
        LiveSourceAudit::recordBlocker($state, 'capture_unsafe_path', '/home/secret/absolute-must-drop.md');
    } else {
        $state['done'] = true;
    }
});
$first = $audit->step('', true);
$wrongToken = false;
try { $audit->step(str_repeat('0', 32), false); } catch (\RuntimeException $e) { $wrongToken = true; }
$GLOBALS['user'] = 2;
$otherUser = LiveSourceAudit::current();
$GLOBALS['user'] = 1;
$second = $audit->step($first['runId'], false);
$third = $audit->step($first['runId'], false);

$GLOBALS['operation'] = ['status' => 'capturing'];
$busyRejected = false;
try { $audit->step('', true); } catch (\RuntimeException $e) { $busyRejected = true; }

$GLOBALS['operation'] = null;
$raceAudit = new LiveSourceAudit(static function (array &$state): void {
    $replacement = LiveSourceAudit::initialState(str_repeat('f', 32));
    $GLOBALS['cache']['wrb_source_audit_1'] = $replacement;
    $state['done'] = true;
});
$raceRejected = false;
try { $raceAudit->step('', true); } catch (\RuntimeException $e) { $raceRejected = true; }

echo json_encode([
    'first' => $first,
    'second' => $second,
    'sameAfterDone' => $second === $third,
    'calls' => $calls,
    'wrongToken' => $wrongToken,
    'otherUser' => $otherUser,
    'busyRejected' => $busyRejected,
    'raceRejected' => $raceRejected,
    'afterRace' => LiveSourceAudit::current(),
]);
PHP);
        self::assertFalse($result['first']['done']);
        self::assertTrue($result['first']['warning']);
        self::assertTrue($result['second']['done']);
        self::assertTrue($result['sameAfterDone']);
        self::assertSame(2, $result['calls']);
        self::assertTrue($result['wrongToken']);
        self::assertNull($result['otherUser']);
        self::assertTrue($result['busyRejected']);
        self::assertTrue($result['raceRejected']);
        self::assertSame(str_repeat('f', 32), $result['afterRace']['runId']);
        self::assertCount(1, $result['second']['samples']);
        self::assertSame('wp-content/plugins/demo/conductor:newTrack.md', $result['second']['samples'][0]['path']);
        self::assertStringNotContainsString('/home/secret', json_encode($result));
    }

    public function testCorruptCachedReportLeavesTheScreenAvailableForRescanning(): void
    {
        $result = $this->runScript(<<<'PHP'
function esc_html($value){return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
$GLOBALS['cache']['wrb_source_audit_1']=['runId'=>['/private-server-path']];
$method=new \ReflectionMethod(LiveAdminView::class,'sourceAudit');if (\PHP_VERSION_ID < 80100) { $method->setAccessible(true); }
ob_start();$method->invoke(null,false);$html=ob_get_clean();
echo json_encode(['html'=>$html]);
PHP);
        self::assertStringContainsString('未確認として', $result['html']);
        self::assertStringContainsString('data-wrb-source-check', $result['html']);
        self::assertStringContainsString('data-wrb-source-done="0"', $result['html']);
        self::assertStringNotContainsString('private-server-path', $result['html']);
    }

    private function runScript(string $body): array
    {
        $root = Fixture::temp();
        $setup = <<<'PHP'
<?php
namespace WordPressR2Backup;
$GLOBALS['cache']=[]; $GLOBALS['user']=1; $GLOBALS['operation']=null; $wpdb=(object)['prefix'=>'wp_'];
function get_current_user_id(){return $GLOBALS['user'];}
function get_option($name,$default=null){return $name==='wrb_live_operation'?($GLOBALS['operation']??$default):$default;}
function get_transient($name){return $GLOBALS['cache'][$name]??false;}
function set_transient($name,$value,$expiry){$GLOBALS['cache'][$name]=$value;return true;}
require AUTOLOAD;
PHP;
        $setup = str_replace('AUTOLOAD', var_export(dirname(__DIR__) . '/vendor/autoload.php', true), $setup);
        Fixture::write($root, 'run.php', $setup . "\n" . $body);
        $process = proc_open([PHP_BINARY, $root . '/run.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        return json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    }
}
