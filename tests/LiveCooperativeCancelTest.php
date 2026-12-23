<?php
declare(strict_types=1);

namespace WordPressR2Backup\Tests;

use PHPUnit\Framework\TestCase;

final class LiveCooperativeCancelTest extends TestCase
{
    protected function tearDown(): void
    {
        Fixture::cleanup();
    }

    public function testCancelCooperativelyStopsActiveCapturingWorkerHoldingOperationLock(): void
    {
        $base = Fixture::temp();
        $site = $base . '/site';
        $workspaceBase = $base . '/workspaces';
        $optionsFile = $base . '/options.json';
        $readyFlag = $base . '/worker-ready';
        mkdir($site, 0755);
        mkdir($workspaceBase, 0700);

        $token = str_repeat('a', 64);
        $opId = str_repeat('b', 64);
        $snapId = str_repeat('c', 64);
        $initialOptions = [
            'wrb_live_workspace_token' => $token,
            'wrb_live_operation' => [
                'id' => $opId,
                'snapshotId' => $snapId,
                'status' => 'capturing',
                'completed' => 0,
                'total' => 0,
                'startedAt' => '2026-12-23T02:24:05Z',
                'consistencyMode' => 'online',
                'message' => 'ファイルとデータベースを取得しています。',
            ],
        ];
        file_put_contents($optionsFile, json_encode($initialOptions, JSON_THROW_ON_ERROR));

        $bootstrap = sprintf(
            'define("ABSPATH", %s); define("WRB_LIVE_WORKSPACE_BASE", %s); define("WRB_LIVE_PUBLIC_ROOT", %s); require %s; '
            . '$GLOBALS["__opts"] = %s; '
            . 'function home_url(string $p = "/"): string { return "https://example.test" . $p; } '
            . 'function wp_cache_delete($k, $g = ""): bool { return true; } '
            . 'function get_option(string $k, $d = false) { $data = json_decode((string) file_get_contents($GLOBALS["__opts"]), true); return array_key_exists($k, $data) ? $data[$k] : $d; } '
            . 'function update_option(string $k, $v, $a = null): bool { $f = fopen($GLOBALS["__opts"], "c+b"); flock($f, LOCK_EX); $raw = stream_get_contents($f); $data = is_string($raw) && $raw !== "" ? json_decode($raw, true) : []; $data[$k] = $v; rewind($f); ftruncate($f, 0); fwrite($f, json_encode($data)); fflush($f); flock($f, LOCK_UN); fclose($f); return true; } '
            . '$GLOBALS["wpdb"] = new class { public string $prefix = "wp_"; public string $options = "wp_options"; public string $last_error = ""; public function suppress_errors(bool $s = true): bool { return false; } public function prepare(string $q, ...$a): string { return $a[0] ?? ""; } public function get_var(string $k) { return get_option($k, null); } }; ',
            var_export($site . '/', true),
            var_export($workspaceBase, true),
            var_export($site, true),
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($optionsFile, true)
        );

        $settingsCode = '$settings = ["accountId" => str_repeat("1", 32), "bucket" => "test-bucket", "accessKeyId" => str_repeat("2", 32), "secretAccessKey" => str_repeat("3", 64), "unitId" => str_repeat("4", 64), "recipients" => [], "retentionDays" => 30, "policy" => ["version" => 2, "preset" => "full"]];';

        $workerCode = $bootstrap . $settingsCode . '
            $backup = new \WordPressR2Backup\LiveBackup($settings);
            $ws = $backup->workspace();
            $jobDir = $ws . "/job-" . ' . var_export($opId, true) . ';
            mkdir($jobDir, 0700);
            file_put_contents($jobDir . "/partial.tmp", "in-flight");
            chmod($jobDir . "/partial.tmp", 0600);
            $history = new \WordPressR2Backup\BackupHistory($ws);
            $state = get_option("wrb_live_operation");
            $history->start($state, $settings, "online");
            $lock = fopen($ws . "/operation.lock", "c+be");
            chmod($ws . "/operation.lock", 0600);
            flock($lock, LOCK_EX);
            touch(' . var_export($readyFlag, true) . ');
            $ref = new \ReflectionClass($backup);
            $rop = $ref->getMethod("recordOnlineProgress");
            if (PHP_VERSION_ID < 80100) { $rop->setAccessible(true); }
            $cancelUnderLock = $ref->getMethod("cancelUnderLock");
            if (PHP_VERSION_ID < 80100) { $cancelUnderLock->setAccessible(true); }
            $current = [];
            $lastRefresh = time();
            try {
                for ($i = 0; $i < 60; ++$i) {
                    usleep(100000);
                    $args = [&$current, ["phase" => "capture", "entries" => $i * 100], ' . var_export($opId, true) . ', &$lastRefresh, false];
                    $rop->invokeArgs($backup, $args);
                }
                echo "UNEXPECTED_COMPLETED";
            } catch (\WordPressR2Backup\CaptureCancelled $cancelled) {
                $cancelUnderLock->invoke($backup, $state);
                echo "WORKER_CANCELLED";
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        ';

        $worker = proc_open(
            [PHP_BINARY, '-r', $workerCode],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $workerPipes
        );
        self::assertIsResource($worker);

        $deadline = microtime(true) + 5.0;
        while (!file_exists($readyFlag) && microtime(true) < $deadline) {
            usleep(50000);
        }
        self::assertFileExists($readyFlag, 'Worker did not acquire operation.lock in time.');

        $cancelCode = $bootstrap . $settingsCode . '
            $backup = new \WordPressR2Backup\LiveBackup($settings);
            $backup->cancel(10000);
            echo "ADMIN_CANCEL_RETURNED";
        ';
        $canceller = proc_open(
            [PHP_BINARY, '-r', $cancelCode],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $cancelPipes
        );
        self::assertIsResource($canceller);

        $cancelOut = stream_get_contents($cancelPipes[1]);
        $cancelErr = stream_get_contents($cancelPipes[2]);
        fclose($cancelPipes[1]);
        fclose($cancelPipes[2]);
        $cancelExit = proc_close($canceller);

        $workerOut = stream_get_contents($workerPipes[1]);
        $workerErr = stream_get_contents($workerPipes[2]);
        fclose($workerPipes[1]);
        fclose($workerPipes[2]);
        $workerExit = proc_close($worker);

        self::assertSame(0, $cancelExit, (string) $cancelErr);
        self::assertSame('ADMIN_CANCEL_RETURNED', $cancelOut);
        self::assertSame(0, $workerExit, (string) $workerErr);
        self::assertSame('WORKER_CANCELLED', $workerOut);

        $finalOptions = json_decode((string) file_get_contents($optionsFile), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('cancelled', $finalOptions['wrb_live_operation']['status'] ?? null);

        $wsDirs = glob($workspaceBase . '/wrb-live-*');
        self::assertCount(1, $wsDirs);
        self::assertDirectoryDoesNotExist($wsDirs[0] . '/job-' . $opId);
        self::assertFileDoesNotExist($wsDirs[0] . '/cancel-' . $opId . '.json');
    }
}
