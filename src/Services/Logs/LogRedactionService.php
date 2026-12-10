<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Logs;

use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;

/**
 * Masks secrets and personal data in log text, with the masks turned on in mcp-ops.masks and mcp-ops.custom_masks.
 */
final readonly class LogRedactionService
{
    /** @var array<string, string> */
    private const array SECRETS = [
        '~https?://(?:(?:canary|ptb)\.)?discord(?:app)?\.com/api(?:/v\d+)?/webhooks/[^\s"\'<>\\\\]+~i' => 'https://discord.com/api/webhooks/[secret]',
        '~(\bauthorization\b["\']?\s*(?:=>|[:=])\s*["\']?(?:(?:basic|bearer|bot)\s+)?)[^\s"\',;}\]]+~i' => '$1[secret]',
        '~\b(bearer\s+)[\w\-.\~+/]+=*~i' => '$1[secret]',
        '~([?&](?:key|token|access_token|refresh_token|api_key|client_secret|password|signature)=)[^&\s"\'#<>\\\\]+~i' => '$1[secret]',
    ];

    private const string EMAIL = '~[\w.%+-]+@[a-z\d-]+(?:\.[a-z\d-]+)*\.[a-z]{2,}~i';

    private const string USER_ID = '~("userId":)\s*(?:\d+|"[^"]*")~';

    /** A namespaced class, then the key of the model: Horizon tags a queued job with every model it carries. */
    private const string MODEL_TAG = '~^((?:[a-z_\x80-\xff][\w\x80-\xff]*\\\\)+[a-z_\x80-\xff][\w\x80-\xff]*):.+$~is';

    private const string IPV4 = '~(?<!\d)(?<!\d\.)(?:\d{1,3}\.){3}\d{1,3}(?!\.?\d)~';

    /** Loose on purpose: filter_var() then tells an address from a time like 12:00:01. */
    private const string IPV6 = '~(?<![\w:])[\da-f]*:[\da-f]*:[\da-f:]*(?![\w:])~i';

    private const string SQL = '~SQL: [^\n]*~';

    private const string QUOTED = "~'(?:[^'\\\\]|\\\\.|'')*'~";

    /** The location up to "): " or "]: ", then the call with its arguments. */
    private const string FRAME_CALL = '~^(#\d+ .*?[)\]]: )(.*)$~';

    /**
     * @param  list<MaskEnum>  $masks
     * @param  array<string, string>  $customMasks  Regex => replacement.
     */
    public function __construct(
        public array $masks,
        private array $customMasks,
    ) {}

    public function redact(string $text): string
    {
        $text = self::masked(preg_replace(array_keys($this->customMasks), $this->customMasks, $text));

        if ($this->applies(MaskEnum::Secrets)) {
            $text = self::masked(preg_replace(array_keys(self::SECRETS), self::SECRETS, $text));
        }

        if ($this->applies(MaskEnum::Emails)) {
            $text = self::masked(preg_replace(self::EMAIL, '[email]', $text));
        }

        if ($this->applies(MaskEnum::UserIds)) {
            $text = self::masked(preg_replace(self::USER_ID, '$1"[user]"', $text));
        }

        if ($this->applies(MaskEnum::IpAddresses)) {
            $text = self::masked(preg_replace_callback(self::IPV4, $this->maskAddress(...), $text));
            $text = self::masked(preg_replace_callback(self::IPV6, $this->maskAddress(...), $text));
        }

        if (! $this->applies(MaskEnum::SqlValues)) {
            return $text;
        }

        // Bound values carry user input, so the query keeps only its shape.
        return self::masked(preg_replace_callback(self::SQL, static fn (array $query): string => self::masked(preg_replace(self::QUOTED, "'?'", $query[0])), $text));
    }

    /**
     * A tag of a queued job, whose model tags, such as App\Models\User:42, carry the key of a model under the user_ids mask.
     */
    public function redactTag(string $tag): string
    {
        $tag = $this->redact($tag);

        if (! $this->applies(MaskEnum::UserIds)) {
            return $tag;
        }

        return preg_replace(self::MODEL_TAG, '$1:[key]', $tag) ?? $tag;
    }

    /**
     * String arguments of a call can carry user input cut short of any full pattern.
     */
    public function redactFrame(string $frame): string
    {
        if (! $this->applies(MaskEnum::CallArguments)) {
            return $frame;
        }

        return preg_replace_callback(
            self::FRAME_CALL,
            static fn (array $parts): string => $parts[1].preg_replace("~'[^']*'~", "'…'", $parts[2]),
            $frame,
        ) ?? $frame;
    }

    public function applies(MaskEnum $mask): bool
    {
        return in_array($mask, $this->masks, true);
    }

    /**
     * The masks applied, as the meta of every tool reports them: the built-in ones by their names in mcp-ops.masks, and how many of the application's own.
     *
     * @return array{masks: list<string>, customMasks: int}
     */
    public function maskMeta(): array
    {
        return [
            'masks' => array_map(static fn (MaskEnum $mask): string => $mask->value, $this->masks),
            'customMasks' => count($this->customMasks),
        ];
    }

    /**
     * What a replacement left of the text, or nothing when its regex failed, so a mask that cannot run never lets the text through unmasked.
     */
    private static function masked(?string $text): string
    {
        return $text ?? '';
    }

    /**
     * @param  array<int|string, string>  $candidate
     */
    private function maskAddress(array $candidate): string
    {
        return filter_var($candidate[0], FILTER_VALIDATE_IP) === false ? $candidate[0] : '[ip]';
    }
}
