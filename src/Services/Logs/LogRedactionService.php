<?php

declare(strict_types=1);

namespace Fkrzski\LaravelMcpOps\Services\Logs;

use Fkrzski\LaravelMcpOps\Enums\Logs\MaskEnum;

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

    /** The query of a QueryException, up to the ")" closing "(Connection: …, SQL: …)" before the context or the file of the exception, else to the end. Its first group is the name of the connection, empty without one. */
    private const string QUERY = '~(?|\(Connection: ([^,(]*+)(?:, (?!SQL: )[^,(]*+)*+, |())SQL: \K(?:[^)]++|\)(?! \{"| (?:at|in) (?:[A-Za-z]:)?[\\\\/]\S*:\d+|\s*\z))*+~';

    private const string KEYWORDS = 'select|distinct|from|where|and|or|not|in|is|null|like|ilike|between|exists|any|some|all|as|on|using|join|inner|outer|left|right|full|cross|natural|lateral|order|group|by|asc|desc|nulls|first|last|having|limit|offset|fetch|next|rows?|only|top|union|intersect|except|insert|into|values?|default|ignore|replace|update|set|delete|truncate|returning|duplicate|key|conflict|do|nothing|with|recursive|case|when|then|else|end|true|false|for|share|lock|nowait|skip|locked|of|escape|collate|interval|similar|to|regexp|rlike|binary|over|partition|window|filter|within|aggregate|create|alter|drop|table|index|unique|primary|foreign|references|constraint|check|cascade|restrict|column|add|if|view|current_date|current_time|current_timestamp';

    /** The words before a "(" that stay, as any other could end a value: Jane Doe(admin). */
    private const string FUNCTIONS = 'abs|against|any_value|array_(?:agg|length)|avg|bigint|bit_(?:and|or)|bool_(?:and|or)|cast|ceil(?:ing)?|char|char_length|coalesce|concat(?:_ws)?|convert|count|cume_dist|curdate|date|date_(?:add|format|part|sub|trunc)|date(?:add|diff|name|part|time)|day|dayof(?:month|week|year)|decimal|dense_rank|extract|field|find_in_set|first_value|floor|format|from_unixtime|generate_series|getdate|greatest|group_concat|hour|if|ifnull|iif|inet_(?:aton|ntoa)|instr|int|integer|isnull|jsonb?(?:_[a-z]++)*+|julianday|lag|last_insert_id|last_value|lcase|lead|least|len|length|ln|locate|log|lower|lpad|ltrim|make_(?:date|interval)|match|max|md5|min|minute|mod|month|now|nth_value|ntile|nullif|numeric|nvl|octet_length|percent_rank|percentile_(?:cont|disc)|position|pow|power|quarter|rand|random|rank|regexp_(?:instr|like|match|matches|replace|substr)|repeat|reverse|round|row_number|rpad|rtrim|second|sha[12]|sign|similarity|sleep|soundex|split_part|sqrt|st_[a-z]++|stddev|str_to_date|strftime|string_agg|strpos|substr|substring(?:_index)?|sum|time|timediff|timestamp|timestamp(?:add|diff)|to_(?:char|date|number|timestamp|tsvector)|(?:plainto_|phraseto_|websearch_to_|to_)tsquery|total|trim|trunc|ts_rank|ucase|unix_timestamp|unixepoch|unnest|upper|uuid|varchar|variance|week|weekday|year|yearweek';

    /** JSON as a binding, in the context of a record with its quotes escaped, as its strings would read as names. */
    private const string JSON = '[\[{](?:[^\[\]{}"\\\\]++|"(?:[^"\\\\]++|\\\\.)*+"|\\\\"(?:[^"\\\\]++|\\\\{4}|\\\\{3}"|\\\\{2}|\\\\[^"\\\\])*+\\\\"|\\\\[nrt]|(?&json))*+[\]}]';

    /** JSON, which runs to the end when it never closes, but not a name in brackets. */
    private const string JSON_TOKEN = '(?=[\[{]\s*+(?:["\[{\]}\d\\\\-]|(?:true|false|null)\b))(?:(?&json)[^\s(),]*+|[\s\S]*+)';

    /** What a string may follow without a space: an operator with the word before it, and an introducer such as E or N. */
    private const string STRING_PREFIX = '(?:[^\s(),\']*[=<>!|+\-*/%&\~^])?(?:[enbx]|_\w++)?';

    /** A word that is no keyword, function, operator or quoted name, so a value: Laravel writes bindings without quotes. */
    private const string WORD = '(?:(?:[=!<>+\-*/%|&@#\~^?:;.]+|'.self::KEYWORDS.'|(?&name)(?:\.(?:(?&name)|\*))*(?:::[a-z_]\w*)*|\??(?:::[a-z_]\w*)+)(?![^\s(),])|(?:'.self::FUNCTIONS.')(?=\())(*SKIP)(*FAIL)|[^\s(),]+';

    /** A value of a query: JSON, a string, which runs to the end when it never closes, or a word. */
    private const string QUERY_TOKEN = '~(?(DEFINE)(?<name>`[^`\s(),]*`|\\\\?"[^"\\\\\s(),]*\\\\?"|\[[a-z_][\w-]*\])(?<json>'.self::JSON.'))'.self::JSON_TOKEN.'|'.self::STRING_PREFIX.'\'(?:[^\']++|\'\'|\'(?=\w))*+(?:\'|\z)|'.self::WORD.'~i';

    /** On MySQL only backticks hold a name, double quotes hold a string, and a backslash is an escape. */
    private const string MYSQL_QUERY_TOKEN = '~(?(DEFINE)(?<name>`[^`\s(),]*`)(?<json>'.self::JSON.'))'.self::JSON_TOKEN.'|(?:[^\s(),"\']*[=<>!|+\-*/%&\~^])?(?:_\w++)?(?:\\\\?"[^"]*+(?:"|\z))++[^\s(),]*+|'.self::STRING_PREFIX.'\'(?:[^\'\\\\]++|\\\\.|\'\'|\'(?=\w))*+(?:\'|\z)|'.self::WORD.'~i';

    /** The words of one value, with those in double quotes, as SQL puts no name right next to a value. */
    private const string VALUE_WORDS = '~(?:\\\\?"[^"\\\\\s(),]*\\\\?"\s++)*+(?:(?<!\?)\?(?!\?)(?:\s++(?:\?(?!\?)|\\\\?"[^"\\\\\s(),]*\\\\?"))*+|(*SKIP)(*FAIL))~';

    /** What follows the message of a driver: the connection, the file of the exception or the context of the record. */
    private const string AFTER_ERROR = ' \(Connection: | (?:at|in) (?:[A-Za-z]:)?[\\\\/]\S*:\d| \{\\\\?"(?:userId|exception)\\\\?"';

    /** The end of a line of that message, so that a quote, a bracket or a line break in a value does not end the value. */
    private const string ERROR_END = '(?='.self::AFTER_ERROR.'|\h*+(?:\n|\\\\n)(?:LINE \d|[A-Z]++:  |\[|\#\d|Stack trace:)|\s*+\z)';

    /** MySQL's Duplicate entry '…' for key '…' and Incorrect integer value: '…' for column '…' at row 1. */
    private const string MYSQL_VALUE = '~\b(?:Duplicate entry|incorrect [\w()]++ value:) \'\K(?:(?!\'(?: for key \'[^\'\n]*+\'| for column \S++ at row \d++| for function \S++)?'.self::ERROR_END.'|'.self::AFTER_ERROR.')[\s\S])*+~i';

    /** The rest of a query MySQL could not read. */
    private const string MYSQL_NEAR = '~\bto use near \'\K(?:(?!\' at line \d|'.self::AFTER_ERROR.')[\s\S])*+~';

    /** The input PostgreSQL could not read, as in: for type bigint: "jane", and SQLite's unrecognized token: "…". */
    private const string INVALID_INPUT = '~SQLSTATE\[(?:(?!: \\\\?")[^\n])*+: (\\\\?")\K(?:(?!\1'.self::ERROR_END.'|'.self::AFTER_ERROR.')[\s\S])*+~';

    /** The piece of the query PostgreSQL repeats over a "^", cut at both ends, so it cannot be told what in it is a value. */
    private const string QUERY_LINE = '~(?:\n|\\\\n)LINE \d+: \K(?:(?!\\\\n *\^)[^\n])*+~';

    /** What PostgreSQL and SQLite could not read a query past, which can be the rest of it. */
    private const string QUERY_NEAR = '~\b(?:at or|General error: 1) near (\\\\?")\K(?:(?!\1(?:: syntax error)?'.self::ERROR_END.'|'.self::AFTER_ERROR.')[\s\S])++~';

    /** The JSON PostgreSQL could not read. */
    private const string INVALID_JSON = '~(DETAIL:  (?:Token|Expected [^\n]*?, but found) (\\\\?"))(?:(?!\2(?: is invalid)?\.'.self::ERROR_END.'|'.self::AFTER_ERROR.')[\s\S])*+~';

    /** Where PostgreSQL shows that JSON, or the bindings when told to. */
    private const string VALUE_CONTEXT = '~\b(?:JSON data, line \d+: |portal (?:"[^"\n]*+" )?(?:with parameters: |parameter ))\K(?:(?!'.self::AFTER_ERROR.'|\n[a-z ]*+portal )[\s\S])*+~';

    /** PostgreSQL's Key (columns)=(values), with the columns kept; with an ending nobody listed the rest of the line goes. */
    private const string KEY_VALUES = '~(\bkey (\((?:[^()\n]++|(?2))*\))=\()(?:(?:(?!\)(?: (?:already exists|is not present|is still referenced|conflicts with)|\.'.self::ERROR_END.')|\bkey \()[\s\S])*+(?=\)[ .])|[^\n]*+)~i';

    /** The row PostgreSQL's Failing row contains (…). and SQL Server's The duplicate key value is (…). carry. */
    private const string ROW_VALUES = '~(\b(?:failing row contains|duplicate key value is) \()(?:(?!\)\.'.self::ERROR_END.'|'.self::AFTER_ERROR.')[\s\S])*+~i';

    /** A database error as its driver words it, which quotes the values it names. */
    private const string DRIVER_MESSAGE = '~SQLSTATE\[[^\n]*~';

    /** A quote followed by a letter belongs to the value, as in 'O'Brien'; (*SKIP) reads past a quote that never closes once, not once for every quote after it. */
    private const string QUOTED = "~'(?:[^'\\\\]++|\\\\.|''|'(?=\\w))*+(*SKIP)'~";

    /** PostgreSQL quotes the input it cannot read in double quotes, as in: for type bigint: "jane" or value "123" is out of range. */
    private const string DOUBLE_QUOTED = '~(: |\bvalue )(\\\\?")(?:[^"\\\\]++|(?!\2(?!\S)).)*+(*SKIP)\2(?!\S)~';

    /** The location up to "): " or "]: ", then the call with its arguments. */
    private const string FRAME_CALL = '~^(#\d+ .*?[)\]]: )(.*)$~';

    /**
     * @param  list<MaskEnum>  $masks
     * @param  array<string, string>  $customMasks  Regex => replacement.
     * @param  array<string, string>  $connectionDrivers  Connection => driver.
     */
    public function __construct(
        public array $masks,
        private array $customMasks,
        private array $connectionDrivers = [],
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

        $text = self::masked(preg_replace([self::QUERY_LINE, self::MYSQL_VALUE, self::MYSQL_NEAR, self::INVALID_INPUT, self::INVALID_JSON, self::VALUE_CONTEXT, self::KEY_VALUES, self::ROW_VALUES], ['?', '?', '?', '?', '$1?', '?', '$1?', '$1?'], $text));
        $text = self::masked(preg_replace_callback(self::QUERY_NEAR, fn (array $near): string => $this->maskQuery($near[0], false), $text));
        // The query goes first, so a quote in an unquoted binding cannot pair up with one of the driver's message.
        $text = self::masked(preg_replace_callback(self::QUERY, fn (array $query): string => $this->maskQuery($query[0], $this->isMySql($query[1], $query[0])), $text));

        return self::masked(preg_replace_callback(self::DRIVER_MESSAGE, static fn (array $message): string => self::masked(preg_replace([self::QUOTED, self::DOUBLE_QUOTED], ["'?'", '$1$2?$2'], $message[0])), $text));
    }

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
     * A connection made at runtime, such as the one of a tenant, or of a driver of its own tells by its query: Laravel writes names in backticks for MySQL alone.
     */
    private function isMySql(string $connection, string $query): bool
    {
        return match ($this->connectionDrivers[explode('::', $connection)[0]] ?? null) {
            'mysql', 'mariadb' => true,
            'pgsql', 'sqlite', 'sqlsrv' => false,
            default => str_contains($query, '`'),
        };
    }

    private function maskQuery(string $query, bool $mySql): string
    {
        $masked = self::masked(preg_replace_callback($mySql ? self::MYSQL_QUERY_TOKEN : self::QUERY_TOKEN, static fn (array $token): string => str_starts_with($token[0], "'") ? "'?'" : '?', $query));

        return self::masked(preg_replace(self::VALUE_WORDS, '?', $masked));
    }

    /**
     * @param  array<int|string, string>  $candidate
     */
    private function maskAddress(array $candidate): string
    {
        return filter_var($candidate[0], FILTER_VALIDATE_IP) === false ? $candidate[0] : '[ip]';
    }
}
