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

    /** The query of a QueryException, up to the ")" closing "(Connection: …, SQL: …)" before the context or the file of the exception, else to the end. */
    private const string QUERY = '~SQL: \K(?:[^)]++|\)(?! \{"| (?:at|in) (?:[A-Za-z]:)?[\\\\/]\S*:\d+|\s*\z))*+~';

    /** A literal, or a word that is no keyword, function, operator or quoted name, so a value: Laravel writes bindings without quotes. A literal that never closes runs to the end. */
    private const string QUERY_TOKEN = '~(?(DEFINE)(?<name>`[^`\s(),]*`|\\\\?"[^"\\\\\s(),]*\\\\?"|\[[a-z_][\w-]*\]))\'(?:[^\'\\\\]++|\\\\.|\'\'|\'(?=\w))*+(?:\'|\z)|(?:(?:[=!<>+\-*/%|&@#\~^?:;.]+|select|distinct|from|where|and|or|not|in|is|null|like|ilike|between|exists|any|some|all|as|on|using|join|inner|outer|left|right|full|cross|natural|lateral|order|group|by|asc|desc|nulls|first|last|having|limit|offset|fetch|next|rows?|only|top|union|intersect|except|insert|into|values?|default|ignore|replace|update|set|delete|truncate|returning|duplicate|key|conflict|do|nothing|with|recursive|case|when|then|else|end|true|false|for|share|lock|nowait|skip|locked|of|escape|collate|interval|similar|to|regexp|rlike|binary|over|partition|window|filter|within|aggregate|create|alter|drop|table|index|unique|primary|foreign|references|constraint|check|cascade|restrict|column|add|if|view|current_date|current_time|current_timestamp|(?&name)(?:\.(?:(?&name)|\*))*(?:::[a-z_]\w*)*|\??(?:::[a-z_]\w*)+)(?![^\s(),])|[a-z_]\w*(?=\())(*SKIP)(*FAIL)|[^\s(),]+~i';

    /** A database error as its driver words it, which quotes the values it names. */
    private const string DRIVER_MESSAGE = '~SQLSTATE\[[^\n]*~';

    /** A quote followed by a letter belongs to the value, as in 'O'Brien'; (*SKIP) reads past a quote that never closes once, not once for every quote after it. */
    private const string QUOTED = "~'(?:[^'\\\\]++|\\\\.|''|'(?=\\w))*+(*SKIP)'~";

    /** PostgreSQL quotes the input it cannot read in double quotes, as in: for type bigint: "jane" or value "123" is out of range. */
    private const string DOUBLE_QUOTED = '~(: |\bvalue )(\\\\?")(?:[^"\\\\]++|(?!\2(?!\S)).)*+(*SKIP)\2(?!\S)~';

    /** PostgreSQL's Key (columns)=(values), with the columns kept; with an ending nobody listed the rest of the line goes. */
    private const string KEY_VALUES = '~(\bkey (\((?:[^()\n]++|(?2))*\))=\()(?:[^)\n]++|\)(?! already exists| is not present| is still referenced| conflicts with|\.(?!\S)))*+~i';

    /** The row PostgreSQL's Failing row contains (…). and SQL Server's The duplicate key value is (…). carry. */
    private const string ROW_VALUES = '~(\b(?:failing row contains|duplicate key value is) \()(?:[^)\n]++|\)(?!\.(?!\S)))*+~i';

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

        // The query goes first, so a quote in an unquoted binding cannot pair up with one of the driver's message.
        $text = self::masked(preg_replace_callback(self::QUERY, static fn (array $query): string => self::maskQuery($query[0]), $text));
        $text = self::masked(preg_replace_callback(self::DRIVER_MESSAGE, static fn (array $message): string => self::masked(preg_replace([self::QUOTED, self::DOUBLE_QUOTED], ["'?'", '$1$2?$2'], $message[0])), $text));

        return self::masked(preg_replace([self::KEY_VALUES, self::ROW_VALUES], '$1?', $text));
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
     * The query with its literals and values replaced; the words of a value with spaces in it, such as a full name, leave one placeholder.
     */
    private static function maskQuery(string $query): string
    {
        $masked = self::masked(preg_replace_callback(self::QUERY_TOKEN, static fn (array $token): string => str_starts_with($token[0], "'") ? "'?'" : '?', $query));

        return self::masked(preg_replace('~\?(?:\s++\?)++~', '?', $masked));
    }

    /**
     * @param  array<int|string, string>  $candidate
     */
    private function maskAddress(array $candidate): string
    {
        return filter_var($candidate[0], FILTER_VALIDATE_IP) === false ? $candidate[0] : '[ip]';
    }
}
