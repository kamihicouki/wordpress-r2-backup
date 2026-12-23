<?php
declare(strict_types=1);
namespace WordPressR2Backup;

final class SourcePathReviewRequired extends \RuntimeException
{
    private ?string $relativePath;

    public function __construct(string $message = '', ?string $relativePath = null, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->relativePath = CaptureBlocker::sanitizeRelativePath($relativePath);
    }

    public function relativePath(): ?string
    {
        return $this->relativePath;
    }
}
