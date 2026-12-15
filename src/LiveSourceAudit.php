<?php
declare(strict_types=1);

namespace WordPressR2Backup;

use RuntimeException;

final class LiveSourceAudit
{
    private const COUNTS = ['entriesChecked', 'selectedEntries', 'excludedEntries', 'blockersTotal'];
    private const MAX_SAMPLES = 10;
    private const MAX_STACK_DEPTH = 128;
    private $stepper;

    public function __construct(?callable $stepper = null)
    {
        $this->stepper = $stepper;
    }

    public static function current(): ?array
    {
        $state = get_transient(self::key());
        return is_array($state) ? self::publicState(self::validate($state)) : null;
    }

    public static function initialState(?string $runId = null): array
    {
        $now = time();
        return [
            'runId' => $runId ?? bin2hex(random_bytes(16)),
            'done' => false,
            'rootIndex' => 0,
            'stack' => [],
            'counts' => array_fill_keys(self::COUNTS, 0),
            'byReason' => [],
            'samples' => [],
            'startedAt' => $now,
            'checkedAt' => $now,
        ];
    }

    public function step(string $runId, bool $restart): array
    {
        $operation = get_option('wrb_live_operation', null);
        if (is_array($operation) && in_array($operation['status'] ?? '', ['queued', 'capturing', 'uploading'], true)) {
            throw new RuntimeException('バックアップ処理中は取得対象ファイルの確認を開始できません。');
        }
        $key = self::key();
        if ($restart) {
            $state = self::initialState();
            if (!set_transient($key, $state, 3600)) { throw new RuntimeException('事前確認の進行状況を保存できません。'); }
        } else {
            $state = get_transient($key);
            if (!is_array($state)) { throw new RuntimeException('事前確認の有効期限が切れました。もう一度確認してください。'); }
            $state = self::validate($state);
            if (!hash_equals($state['runId'], $runId)) { throw new RuntimeException('別の事前確認が開始されています。画面を開き直してください。'); }
            if ($state['done']) { return self::publicState($state); }
        }

        if ($this->stepper !== null) {
            ($this->stepper)($state);
        } else {
            [$roots, $policy] = self::liveRootsAndPolicy();
            self::inspectStep($roots, $policy, $state, 4000, 1.0);
        }

        $state['checkedAt'] = time();
        $state = self::validate($state);
        $latest = get_transient($key);
        if (!is_array($latest) || ($latest['runId'] ?? null) !== $state['runId']) {
            throw new RuntimeException('別の事前確認が開始されています。画面を開き直してください。');
        }
        if (!set_transient($key, $state, 3600)) { throw new RuntimeException('事前確認の進行状況を保存できません。'); }
        return self::publicState($state);
    }

    /**
     * Walk a bounded slice of SourceRoots using a compact sorted directory stack, collecting all blockers without throwing.
     */
    public static function inspectStep(SourceRoots $roots, PrivacyPolicy $policy, array &$state, int $entryBudget = 4000, float $secondsBudget = 1.0): void
    {
        $descriptors = $roots->descriptors();
        $started = microtime(true);
        $processed = 0;

        while ($state['rootIndex'] < count($descriptors)) {
            $root = $descriptors[$state['rootIndex']];
            if ($root['type'] === 'file') {
                $name = basename($root['sourcePath']);
                self::inspectEntry($roots, $policy, $root, $name, $root['sourcePath'], $state);
                ++$processed;
                ++$state['rootIndex'];
                $state['stack'] = [];
                if ($processed >= $entryBudget || (microtime(true) - $started) >= $secondsBudget) { break; }
                continue;
            }

            if ($state['stack'] === []) {
                $state['stack'][] = ['dir' => '', 'after' => ''];
            }

            while ($state['stack'] !== []) {
                $topIndex = count($state['stack']) - 1;
                $relDir = $state['stack'][$topIndex]['dir'];
                $after = $state['stack'][$topIndex]['after'];
                $absDir = $relDir === '' ? $root['sourcePath'] : rtrim($root['sourcePath'], '/') . '/' . $relDir;

                $names = self::readSortedNames($absDir);
                if ($names === null) {
                    $display = $relDir === '' ? basename($root['sourcePath']) : $roots->displayPath($root, $relDir);
                    self::recordBlocker($state, 'capture_unreadable_entry', $display);
                    array_pop($state['stack']);
                    ++$processed;
                    if ($processed >= $entryBudget || (microtime(true) - $started) >= $secondsBudget) { break 2; }
                    continue;
                }

                $advanced = false;
                foreach ($names as $name) {
                    if ($after !== '' && strcmp($name, $after) <= 0) { continue; }
                    $state['stack'][$topIndex]['after'] = $name;
                    $advanced = true;

                    $relPath = $relDir === '' ? $name : $relDir . '/' . $name;
                    $absPath = rtrim($root['sourcePath'], '/') . '/' . $relPath;
                    $descend = self::inspectEntry($roots, $policy, $root, $relPath, $absPath, $state);
                    ++$processed;

                    if ($descend) {
                        if (count($state['stack']) >= self::MAX_STACK_DEPTH) {
                            self::recordBlocker($state, 'capture_unsafe_path', $roots->displayPath($root, $relPath));
                        } else {
                            $state['stack'][] = ['dir' => $relPath, 'after' => ''];
                        }
                    }
                    break;
                }

                if (!$advanced) {
                    array_pop($state['stack']);
                }

                if ($processed >= $entryBudget || (microtime(true) - $started) >= $secondsBudget) {
                    break 2;
                }
            }

            if ($state['stack'] === []) {
                ++$state['rootIndex'];
            }
        }

        if ($state['rootIndex'] >= count($descriptors) && $state['stack'] === []) {
            if ($state['counts']['entriesChecked'] > SourceRoots::MAX_ENTRIES) {
                self::recordBlocker($state, 'capture_entry_limit', null);
            }
            $state['done'] = true;
        }
    }

    private static function inspectEntry(SourceRoots $roots, PrivacyPolicy $policy, array $root, string $relPath, string $absPath, array &$state): bool
    {
        ++$state['counts']['entriesChecked'];
        $display = $roots->displayPath($root, $relPath);
        $scoped = $root['id'] . '/' . $relPath;

        $stat = @lstat($absPath);
        $rawType = is_array($stat) ? ($stat['mode'] & 0170000) : 0;
        $isDir = $rawType === 0040000;

        $decision = self::policyDecision($policy, $display, $scoped, $isDir ? 'directory' : 'file');
        $include = $decision === 'include';
        $descend = $isDir && $policy->shouldTraversePath($display, $scoped);

        if ($include) {
            ++$state['counts']['selectedEntries'];
        } elseif ($decision === 'exclude') {
            ++$state['counts']['excludedEntries'];
        }

        // SourceRoots::directoryEntries always runs safePath on every enumerated child of a visited directory.
        $pathValid = true;
        try {
            FileSafety::validateEntries([['path' => $relPath, 'type' => 'file']]);
        } catch (\InvalidArgumentException $error) {
            $pathValid = false;
            $code = in_array($error->getMessage(), ['Normalized path collision.', 'Duplicate path.', 'A file cannot contain another entry.'], true)
                ? 'capture_path_collision'
                : 'capture_unsafe_path';
            self::recordBlocker($state, $code, $display);
        }

        if ($decision === 'review') {
            self::recordBlocker($state, 'capture_path_review', $display);
        }

        if (!$include && !$descend) {
            return false;
        }

        if (!is_array($stat)) {
            self::recordBlocker($state, 'capture_unreadable_entry', $display);
            return false;
        }

        if (!in_array($rawType, [0040000, 0100000, 0120000], true) || ($stat['mode'] & 07000) !== 0) {
            self::recordBlocker($state, 'capture_special_entry', $display);
            return false;
        }
        if ($rawType !== 0040000 && $stat['nlink'] !== 1) {
            self::recordBlocker($state, 'capture_hardlink', $display);
        }

        if ($rawType === 0120000) {
            if (!self::validSymlink($roots, $policy, $root, $relPath, $absPath, $include)) {
                self::recordBlocker($state, 'capture_unsafe_symlink', $display);
            }
            return false;
        }

        if ($rawType === 0100000 && $include) {
            $stream = @fopen($absPath, 'rb');
            if ($stream === false) {
                self::recordBlocker($state, 'capture_unreadable_entry', $display);
            } else {
                try {
                    if ($stat['size'] > 0 && $stat['size'] <= 65536 && !self::isBinaryMediaExtension($relPath)) {
                        $prefix = @fread($stream, 16384);
                        if (is_string($prefix) && $prefix !== '' && CaptureBlocker::containsAgeIdentity($prefix)) {
                            self::recordBlocker($state, 'capture_private_key_in_source', $display);
                        }
                    }
                } finally {
                    fclose($stream);
                }
            }
        }

        return $isDir && $descend && $pathValid;
    }

    private static function validSymlink(SourceRoots $roots, PrivacyPolicy $policy, array $root, string $relPath, string $absPath, bool $linkSelected): bool
    {
        $target = @readlink($absPath);
        if (!is_string($target) || $target === '' || strlen($target) > 4096 || !mb_check_encoding($target, 'UTF-8')
            || $target[0] === '/' || preg_match('/[\p{Cc}\\\\:]/u', $target) === 1) {
            return false;
        }
        $parts = dirname($relPath) === '.' ? [] : explode('/', dirname($relPath));
        $components = explode('/', $target);
        foreach ($components as $index => $part) {
            if (strlen($part) > 255) { return false; }
            if ($part === '' || $part === '.') { continue; }
            if ($part === '..') {
                if ($parts === []) { return false; }
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
            $prefix = $parts === [] ? $root['sourcePath'] : rtrim($root['sourcePath'], '/') . '/' . implode('/', $parts);
            try { FileSafety::assertNoLinks($prefix); }
            catch (RuntimeException $error) { return false; }
            $prefixStat = @lstat($prefix);
            if (!is_array($prefixStat)) { return false; }
            $prefixType = $prefixStat['mode'] & 0170000;
            if (!in_array($prefixType, [0040000, 0100000], true) || ($prefixStat['mode'] & 07000) !== 0 || ($prefixType !== 0040000 && $prefixStat['nlink'] !== 1)) {
                return false;
            }
            if ($index < count($components) - 1 && $prefixType !== 0040000) { return false; }
        }
        $resolvedRel = implode('/', $parts);
        if ($resolvedRel !== '') {
            try { FileSafety::validateEntries([['path' => $resolvedRel, 'type' => 'file']]); }
            catch (\InvalidArgumentException $error) { return false; }
        }
        $resolvedAbs = $resolvedRel === '' ? $root['sourcePath'] : rtrim($root['sourcePath'], '/') . '/' . $resolvedRel;
        try { FileSafety::assertNoLinks($resolvedAbs); }
        catch (RuntimeException $error) { return false; }
        $resolvedStat = @lstat($resolvedAbs);
        if (!is_array($resolvedStat)) { return false; }
        $resolvedType = $resolvedStat['mode'] & 0170000;
        if (!in_array($resolvedType, [0040000, 0100000], true)) { return false; }
        if (substr($target, -1) === '/' && $resolvedType !== 0040000) { return false; }
        if ($linkSelected && $resolvedRel !== '') {
            $targetDisplay = $roots->displayPath($root, $resolvedRel);
            $targetScoped = $root['id'] . '/' . $resolvedRel;
            $targetDecision = self::policyDecision($policy, $targetDisplay, $targetScoped, $resolvedType === 0040000 ? 'directory' : 'file');
            if ($targetDecision !== 'include') { return false; }
        }
        return true;
    }

    private static function policyDecision(PrivacyPolicy $policy, string $logical, string $scoped, string $type): string
    {
        $decision = $policy->pathAction($logical, $scoped);
        $rules = $policy->rules();
        if ($decision['action'] === 'exclude' || (isset($rules['version']) && !isset($rules['legacy']))
            || in_array($decision['reason'], ['manual', 'public_content_scope'], true)
            || ($decision['reason'] === 'category' && $policy->pathHasExplicitDecision($logical, $scoped))) {
            return in_array($decision['action'], ['include', 'exclude'], true) ? $decision['action'] : 'review';
        }
        if ($type === 'directory') {
            if (in_array($logical, ['wp-admin', 'wp-includes', 'wp-content', 'wp-content/uploads', 'wp-content/plugins', 'wp-content/themes', 'wp-content/mu-plugins'], true)
                || preg_match('~^(?:wp-admin/|wp-includes/|wp-content/(?:plugins|themes|mu-plugins)/)~', $logical) === 1) {
                return 'include';
            }
            if (strpos($logical, 'wp-content/uploads/') === 0 && !$policy->publicContextRules()['scanPublic']) {
                return 'include';
            }
            return 'review';
        }
        return in_array($decision['action'], ['include', 'exclude'], true) ? $decision['action'] : 'review';
    }

    private static function isBinaryMediaExtension(string $path): bool
    {
        return preg_match('/\.(?:jpe?g|png|webp|gif|avif|ico|svgz|woff2?|ttf|otf|eot|mp4|webm|mov|mp3|wav|pdf|zip|gz|tgz|bz2|xz)\z/i', $path) === 1;
    }

    private static function readSortedNames(string $directory): ?array
    {
        try {
            FileSafety::assertNoLinks($directory);
            $iterator = new \DirectoryIterator($directory);
        } catch (\Throwable $error) {
            return null;
        }
        $names = [];
        foreach ($iterator as $item) {
            if ($item->isDot()) { continue; }
            $names[] = $item->getFilename();
        }
        sort($names, SORT_STRING);
        return $names;
    }

    public static function recordBlocker(array &$state, string $code, ?string $relativePath): void
    {
        if (!isset(CaptureBlocker::DETAILS[$code])) {
            $code = 'capture_unsafe_path';
        }
        ++$state['counts']['blockersTotal'];
        $state['byReason'][$code] = ($state['byReason'][$code] ?? 0) + 1;
        $cleanPath = CaptureBlocker::sanitizeRelativePath($relativePath);
        if ($cleanPath !== null && count($state['samples']) < self::MAX_SAMPLES) {
            foreach ($state['samples'] as $existing) {
                if ($existing['path'] === $cleanPath && $existing['code'] === $code) {
                    return;
                }
            }
            $state['samples'][] = ['code' => $code, 'path' => $cleanPath];
        }
    }

    public static function lines(?array $state): array
    {
        if ($state === null) {
            return ['未確認です。ボタンを押すと、バックアップを開始せずに取得を妨げるファイルやリンクがないかを事前確認できます。'];
        }
        $counts = self::counts($state['counts'] ?? null);
        $number = static function (int $value): string { return number_format($value); };
        if (empty($state['done'])) {
            $line = 'ファイルとフォルダーを走査中です（確認済み ' . $number($counts['entriesChecked']) . ' 件 ／ 保存対象 ' . $number($counts['selectedEntries']) . ' 件';
            if ($counts['blockersTotal'] > 0) {
                $line .= ' ／ 要対応 ' . $number($counts['blockersTotal']) . ' 件検出';
            }
            return [$line . '）。この画面を閉じると確認は停止します。'];
        }
        if ($counts['blockersTotal'] === 0) {
            return [
                '確認完了：' . $number($counts['entriesChecked']) . ' 件（保存対象 ' . $number($counts['selectedEntries']) . ' 件・除外 ' . $number($counts['excludedEntries']) . ' 件）を検査し、バックアップを妨げるファイルやリンクは見つかりませんでした。',
            ];
        }
        $lines = [
            '警告：バックアップを取得できない原因が ' . $number($counts['blockersTotal']) . ' 件見つかりました（検査総数 ' . $number($counts['entriesChecked']) . ' 件）。解消または除外するまでバックアップは途中で停止します。',
        ];
        foreach (($state['byReason'] ?? []) as $code => $reasonCount) {
            $detail = CaptureBlocker::describe((string) $code);
            if ($detail === null || !is_int($reasonCount) || $reasonCount < 1) { continue; }
            $lines[] = '・' . $detail['label'] . '（' . $number($reasonCount) . ' 件）：' . $detail['summary'] . ' ' . $detail['next'];
        }
        $samples = $state['samples'] ?? [];
        if (is_array($samples) && $samples !== []) {
            $paths = [];
            foreach ($samples as $sample) {
                if (is_array($sample) && is_string($sample['path'] ?? null)) {
                    $paths[] = $sample['path'];
                }
            }
            if ($paths !== []) {
                $more = $counts['blockersTotal'] > count($paths) ? '（ほか ' . $number($counts['blockersTotal'] - count($paths)) . ' 件）' : '';
                $lines[] = '該当パス' . (count($paths) > 1 ? '（先頭 ' . count($paths) . ' 件）' : '') . '：' . implode(' , ', $paths) . $more;
            }
        }
        return $lines;
    }

    private static function liveRootsAndPolicy(): array
    {
        global $wpdb;
        $settings = LiveSettings::load();
        $rules = is_array($settings) ? LiveSettings::privacyPolicy($settings) : ['version' => 2, 'preset' => 'full'];
        $private = [];
        try { $private[] = LiveSettings::workspace(); }
        catch (\Throwable $error) {}
        if (is_array($settings) && !empty($settings['sharing']['enabled']) && is_string($settings['sharing']['directory'] ?? null) && $settings['sharing']['directory'] !== '') {
            $private[] = $settings['sharing']['directory'];
        }
        $root = rtrim(ABSPATH, '/');
        $roots = isset($rules['legacy'])
            ? new SourceRoots($root, [], $private)
            : SourceRoots::fromWordPress($root, $private);
        $prefix = is_object($wpdb) && is_string($wpdb->prefix ?? null) ? $wpdb->prefix : 'wp_';
        return [$roots, new PrivacyPolicy($rules, $prefix)];
    }

    private static function key(): string
    {
        $user = get_current_user_id();
        if (!is_int($user) || $user < 1) { throw new RuntimeException('管理者としてログインしてください。'); }
        return 'wrb_source_audit_' . $user;
    }

    private static function counts($counts): array
    {
        if (!is_array($counts)) { throw new RuntimeException('事前確認の件数を読み取れません。'); }
        $result = [];
        foreach (self::COUNTS as $name) {
            if (!is_int($counts[$name] ?? null) || $counts[$name] < 0) { throw new RuntimeException('事前確認の件数が不正です。'); }
            $result[$name] = $counts[$name];
        }
        return $result;
    }

    private static function validate(array $state): array
    {
        if (!is_string($state['runId'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/D', $state['runId'])
            || !is_bool($state['done'] ?? null)
            || !is_int($state['rootIndex'] ?? null) || $state['rootIndex'] < 0
            || !is_array($state['stack'] ?? null) || count($state['stack']) > self::MAX_STACK_DEPTH
            || !is_array($state['byReason'] ?? null)
            || !is_array($state['samples'] ?? null)
            || !is_int($state['startedAt'] ?? null) || !is_int($state['checkedAt'] ?? null)) {
            throw new RuntimeException('事前確認の記録が不正です。もう一度確認してください。');
        }
        foreach ($state['stack'] as $frame) {
            if (!is_array($frame) || !is_string($frame['dir'] ?? null) || !is_string($frame['after'] ?? null)) {
                throw new RuntimeException('事前確認の走査位置が不正です。もう一度確認してください。');
            }
        }
        $cleanReasons = [];
        foreach ($state['byReason'] as $code => $count) {
            if (!is_string($code) || !isset(CaptureBlocker::DETAILS[$code]) || !is_int($count) || $count < 0) {
                throw new RuntimeException('事前確認の原因集計が不正です。もう一度確認してください。');
            }
            if ($count > 0) { $cleanReasons[$code] = $count; }
        }
        $cleanSamples = [];
        foreach (array_slice($state['samples'], 0, self::MAX_SAMPLES) as $sample) {
            if (!is_array($sample) || !is_string($sample['code'] ?? null) || !isset(CaptureBlocker::DETAILS[$sample['code']])) {
                throw new RuntimeException('事前確認の該当パス記録が不正です。もう一度確認してください。');
            }
            $cleanPath = CaptureBlocker::sanitizeRelativePath($sample['path'] ?? null);
            if ($cleanPath !== null) {
                $cleanSamples[] = ['code' => $sample['code'], 'path' => $cleanPath];
            }
        }
        $state['counts'] = self::counts($state['counts'] ?? null);
        $state['byReason'] = $cleanReasons;
        $state['samples'] = $cleanSamples;
        return $state;
    }

    private static function publicState(array $state): array
    {
        return [
            'runId' => $state['runId'],
            'done' => $state['done'],
            'counts' => $state['counts'],
            'byReason' => $state['byReason'],
            'samples' => $state['samples'],
            'startedAt' => $state['startedAt'],
            'checkedAt' => $state['checkedAt'],
            'lines' => self::lines($state),
            'warning' => $state['counts']['blockersTotal'] > 0,
        ];
    }
}
