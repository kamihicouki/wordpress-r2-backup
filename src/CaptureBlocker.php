<?php
declare(strict_types=1);

namespace WordPressR2Backup;

final class CaptureBlocker extends \RuntimeException
{
    public const DETAILS = [
        'capture_unsafe_path' => [
            'label' => '使用できない文字を含むパス',
            'summary' => 'ファイル名またはパスに使用できない文字（コロン : やバックスラッシュ \、制御文字など）が含まれるため、取得を中止しました。',
            'next' => '該当ファイルを削除・リネームするか、「保存範囲と除外設定」で親フォルダーごと除外してから再実行してください。',
            'tab' => 'privacy',
        ],
        'capture_unsafe_symlink' => [
            'label' => '非対応のシンボリックリンク',
            'summary' => '取得対象外・除外対象を指す、リンク先が存在しない、または別のリンクを経由するシンボリックリンクがあるため、取得を中止しました。',
            'next' => '該当シンボリックリンクを修正・削除するか、「保存範囲と除外設定」で除外してから再実行してください。',
            'tab' => 'privacy',
        ],
        'capture_hardlink' => [
            'label' => 'ハードリンクされたファイル',
            'summary' => '複数のパスで実体を共有するハードリンクファイルが含まれるため、取得を中止しました。',
            'next' => '通常のファイルへ置き換えるか、「保存範囲と除外設定」で除外してから再実行してください。',
            'tab' => 'privacy',
        ],
        'capture_special_entry' => [
            'label' => '特殊権限または特殊ファイル',
            'summary' => '特殊権限（setuid / setgid / sticky）または特殊ファイル（名前付きパイプ・ソケット等）が含まれるため、取得を中止しました。',
            'next' => '該当ファイルの権限・種別を変更するか、「保存範囲と除外設定」で除外してから再実行してください。',
            'tab' => 'privacy',
        ],
        'capture_unreadable_entry' => [
            'label' => '読み取れないファイルまたはフォルダー',
            'summary' => '読み取れないファイルまたはフォルダーがあるため、取得を中止しました。',
            'next' => 'サーバー上のファイル権限を確認するか、「保存範囲と除外設定」で除外してから再実行してください。',
            'tab' => 'privacy',
        ],
        'capture_entry_limit' => [
            'label' => 'エントリー数上限（500,000件）の超過',
            'summary' => '取得対象のファイル・フォルダー総数が上限（500,000件）を超えたため、取得を中止しました。',
            'next' => '不要なキャッシュや一時フォルダーを削除するか、「保存範囲と除外設定」で除外してから再実行してください。',
            'tab' => 'privacy',
        ],
        'capture_size_limit' => [
            'label' => '保存容量上限の超過',
            'summary' => '取得対象の総容量がバックアップの上限を超えたため、取得を中止しました。',
            'next' => '不要な大容量ファイルを整理するか、「保存範囲と除外設定」で除外してから再実行してください。',
            'tab' => 'privacy',
        ],
        'capture_private_key_in_source' => [
            'label' => '取得対象内のage秘密鍵',
            'summary' => '取得対象の中に復号用のage秘密鍵ファイルが含まれているため、安全のため取得を中止しました。',
            'next' => '秘密鍵ファイルを公開領域・取得対象の外へ移動してから再実行してください。',
            'tab' => 'backup',
        ],
        'capture_source_changed' => [
            'label' => '取得中のファイル変更',
            'summary' => '取得中にファイルまたはフォルダーの内容・サイズ・種別が変更されたため、整合性を保てず取得を中止しました。',
            'next' => '更新処理が落ち着いてから再実行するか、「保守あり」での取得または頻繁に変わるキャッシュ等の除外を検討してください。',
            'tab' => 'backup',
        ],
        'capture_private_overlap' => [
            'label' => '作業領域・索引領域との重複',
            'summary' => 'バックアップの作業領域または重複索引の保存先が取得対象と重なっているため、取得を中止しました。',
            'next' => '作業領域や重複索引の保存先をサイト外の専用ディレクトリへ設定してから再実行してください。',
            'tab' => 'settings',
        ],
        'capture_path_collision' => [
            'label' => '正規化後に衝突するパス',
            'summary' => '同じ名前として扱われるファイルまたはフォルダーがあり、取得を中止しました。',
            'next' => '取得対象のファイル名やフォルダー名と参照元を確認し、名前の衝突を解消してから再実行してください。',
            'tab' => 'backup',
        ],
        'capture_path_review' => [
            'label' => '除外・含有の判断が未確定のパス',
            'summary' => '取得対象に含めるか未確認のファイルがあります。除外設定を確認してください。',
            'next' => '対象に含めるファイルと除外するファイルを確認してください。',
            'tab' => 'privacy',
        ],
        'capture_unsupported_engine' => [
            'label' => '保守なし非対応のDBテーブル',
            'summary' => '保守なしで取得できない形式のデータベーステーブルがあり、取得を中止しました。',
            'next' => '保守を伴う取得が可能か確認してください。',
            'tab' => 'backup',
        ],
        'capture_low_space' => [
            'label' => '作業領域の空き容量不足',
            'summary' => '作業領域の空き容量を確保できないため、取得を停止しました。',
            'next' => 'サーバーのディスク空き容量を確保してから再実行してください。',
            'tab' => 'backup',
        ],
        'capture_storage_wait' => [
            'label' => 'R2保存先の通信待機中',
            'summary' => 'R2保存先への再試行時刻まで通信を待機するため、今回の取得を停止しました。',
            'next' => '再試行可能時刻を過ぎてから再実行してください。',
            'tab' => 'backup',
        ],
    ];

    private string $reasonCode;
    private ?string $relativePath;

    private function __construct(string $message, string $reasonCode, ?string $relativePath = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->reasonCode = isset(self::DETAILS[$reasonCode]) ? $reasonCode : 'capture_failed';
        $this->relativePath = self::sanitizeRelativePath($relativePath);
    }

    public static function forSource(string $sourcePath, string $reason, string $reasonCode, ?string $relativePath = null, ?\Throwable $previous = null): self
    {
        return new self($reason . ' Source: ' . $sourcePath, $reasonCode, $relativePath, $previous);
    }

    public static function withoutSource(string $message, string $reasonCode, ?string $relativePath = null, ?\Throwable $previous = null): self
    {
        return new self($message, $reasonCode, $relativePath, $previous);
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    public function relativePath(): ?string
    {
        return $this->relativePath;
    }

    public static function describe(string $code): ?array
    {
        return self::DETAILS[$code] ?? null;
    }

    /**
     * Classify any capture-phase exception into an allow-listed history/blocker code and optional sanitized relative path.
     *
     * @return array{code: string, path: ?string}
     */
    public static function fromThrowable(\Throwable $error): array
    {
        if ($error instanceof ScheduledStorageLimit) {
            return ['code' => $error->outcome() === 'storage_wait' ? 'capture_storage_wait' : 'capture_low_space', 'path' => null];
        }
        if ($error instanceof self) {
            return ['code' => $error->reasonCode(), 'path' => $error->relativePath()];
        }
        if ($error instanceof SourcePathCollision) {
            return ['code' => 'capture_path_collision', 'path' => $error->relativePath()];
        }
        if ($error instanceof SourcePathReviewRequired) {
            return ['code' => 'capture_path_review', 'path' => $error->relativePath()];
        }
        if ($error instanceof UnsupportedOnlineDatabaseEngine) {
            return ['code' => 'capture_unsupported_engine', 'path' => null];
        }
        return ['code' => 'capture_failed', 'path' => null];
    }

    /**
     * Keep only root-relative paths (never absolute filesystem paths or `..` traversals) and escape control/non-UTF8 bytes.
     */
    public static function sanitizeRelativePath(?string $path): ?string
    {
        if (!is_string($path) || $path === '' || $path[0] === '/' || $path[0] === '\\') {
            return null;
        }
        if (preg_match('~(?:^|/)\.\.(?:/|$)~', $path) === 1) {
            return null;
        }
        $raw = substr($path, 0, 1024);
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $escaped = '';
            $len = strlen($raw);
            for ($i = 0; $i < $len; ++$i) {
                $byte = ord($raw[$i]);
                $escaped .= ($byte >= 0x20 && $byte < 0x7f) ? $raw[$i] : sprintf('\\x%02x', $byte);
            }
            $clean = $escaped;
        } else {
            $clean = preg_replace_callback('/[\p{Cc}]/u', static function (array $m): string {
                $bytes = $m[0];
                $out = '';
                for ($i = 0, $n = strlen($bytes); $i < $n; ++$i) {
                    $out .= sprintf('\\x%02x', ord($bytes[$i]));
                }
                return $out;
            }, $raw);
            if (!is_string($clean)) {
                return null;
            }
        }
        $clean = trim($clean);
        if ($clean === '' || $clean[0] === '/') {
            return null;
        }
        return mb_substr($clean, 0, 300, 'UTF-8');
    }

    public static function containsAgeIdentity(string $prefix): bool
    {
        $offset = 0;
        while (preg_match('/(?:\A|\n)(AGE-SECRET-KEY-1[QPZRY9X8GF2TVDW0S3JN54KHCE6MUA7L]{58})(?:\r?\n|\z)/', $prefix, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $identity = strtolower($match[1][0]);
            $separator = strrpos($identity, '1');
            $hrp = substr($identity, 0, (int) $separator);
            $values = [];
            for ($i = 0, $n = strlen($hrp); $i < $n; ++$i) { $values[] = ord($hrp[$i]) >> 5; }
            $values[] = 0;
            for ($i = 0, $n = strlen($hrp); $i < $n; ++$i) { $values[] = ord($hrp[$i]) & 31; }
            $alphabet = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
            for ($i = (int) $separator + 1, $n = strlen($identity); $i < $n; ++$i) { $values[] = strpos($alphabet, $identity[$i]); }
            $checksum = 1;
            $generators = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
            foreach ($values as $value) {
                $top = $checksum >> 25;
                $checksum = (($checksum & 0x1ffffff) << 5) ^ (int) $value;
                for ($bit = 0; $bit < 5; ++$bit) {
                    if (($top >> $bit) & 1) { $checksum ^= $generators[$bit]; }
                }
            }
            if ($checksum === 1) {
                return true;
            }
            $offset = $match[1][1] + strlen($match[1][0]);
        }
        return false;
    }
}
