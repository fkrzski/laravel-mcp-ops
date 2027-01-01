<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Support\Logs;

use Fkrzski\LaravelMcpOps\Services\Logs\LogRedactionService;
use Illuminate\Support\Str;

/**
 * The message of an error as a group shows it: masked, on one line and without what tells one error from the next of the same kind.
 */
final readonly class MessageSummary
{
    /** @var array<string, string> */
    private const array MARKERS = [
        '~\b[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}\b~i' => '[uuid]',
        // A digit and a letter, so neither a number nor a word.
        '~\b(?=[a-f]*\d)(?=\d*[a-f])[\da-f]{8,}\b~i' => '[hex]',
        // Whole, so v2 or 42S22 keep their digits.
        '~(?<!\w)\d+(?:\.\d+)*+(?!\w)~' => '[number]',
    ];

    /**
     * @param  string  $basePath  The application's directory, which paths in messages are relative to.
     */
    public function __construct(
        private LogRedactionService $logRedactionService,
        private LogLimits $limits,
        private string $basePath,
    ) {}

    /**
     * Masked first, so a marker never cuts a secret or an address short of its mask.
     */
    public function of(string $message): string
    {
        $summary = Str::of($this->logRedactionService->redact($message))
            ->replaceMatches('~(?<![\w./\\\\-])'.preg_quote($this->basePath, '~').'[\\\\/]~', '');

        foreach (self::MARKERS as $pattern => $marker) {
            $summary = $summary->replaceMatches($pattern, $marker);
        }

        return $summary->squish()->limit($this->limits->lineCharacters, '…')->value();
    }
}
