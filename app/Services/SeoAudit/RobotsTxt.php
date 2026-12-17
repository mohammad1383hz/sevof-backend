<?php

namespace App\Services\SeoAudit;

/**
 * خواندن robots.txt طبق RFC 9309: گروه مخصوص ربات ما، وگرنه «*»؛ طولانی‌ترین قانون برنده است
 * و در تساوی Allow. علامت‌های * و $ پشتیبانی می‌شوند.
 */
final class RobotsTxt
{
    /** @var list<array{allow:bool, pattern:string}> */
    private array $rules = [];

    /** @var list<array{allow:bool, pattern:string}> قوانین گروه «*» برای اینکه ببینیم گوگل هم بسته است یا نه */
    private array $starRules = [];

    public ?float $crawlDelay = null;

    /** @var list<string> */
    public array $sitemaps = [];

    public function __construct(string $content, string $agentToken)
    {
        $groups = [];
        $current = null;
        $lastWasAgent = false;
        $agentToken = strtolower($agentToken);

        foreach (preg_split('/\r\n|\r|\n/', $content) as $line) {
            $line = trim((string) preg_replace('/#.*/', '', $line));

            if (! str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key = strtolower($key);

            if ($key === 'sitemap') {
                $this->sitemaps[] = $value;

                continue;
            }

            if ($key === 'user-agent') {
                // چند user-agent پشت سر هم یک گروه‌اند
                if (! $lastWasAgent) {
                    $groups[] = ['agents' => [], 'rules' => [], 'delay' => null];
                    $current = array_key_last($groups);
                }
                $groups[$current]['agents'][] = strtolower($value);
                $lastWasAgent = true;

                continue;
            }

            $lastWasAgent = false;

            if ($current === null) {
                continue;
            }

            if ($key === 'allow' || $key === 'disallow') {
                // «Disallow:» خالی یعنی همه مجاز است
                if ($value !== '') {
                    $groups[$current]['rules'][] = ['allow' => $key === 'allow', 'pattern' => $value];
                }
            } elseif ($key === 'crawl-delay' && is_numeric($value)) {
                $groups[$current]['delay'] = (float) $value;
            }
        }

        $mine = null;
        $star = null;

        foreach ($groups as $group) {
            foreach ($group['agents'] as $agent) {
                if ($agent === '*') {
                    $star ??= $group;
                } elseif ($agent !== '' && str_contains($agentToken, $agent)) {
                    $mine ??= $group;
                }
            }
        }

        $chosen = $mine ?? $star;
        $this->rules = $chosen['rules'] ?? [];
        $this->crawlDelay = $chosen['delay'] ?? null;
        $this->starRules = $star['rules'] ?? [];
    }

    public function allows(string $url): bool
    {
        return self::decide($this->rules, self::pathOf($url));
    }

    /** آیا «Disallow: /» برای همه‌ی ربات‌ها (گروه *) کل سایت را بسته است. */
    public function blocksEverything(): bool
    {
        return ! self::decide($this->starRules, '/') && ! self::decide($this->starRules, '/'.bin2hex(random_bytes(4)));
    }

    private static function pathOf(string $url): string
    {
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];

        return isset($parts['query']) ? $path.'?'.$parts['query'] : $path;
    }

    /** @param  list<array{allow:bool, pattern:string}>  $rules */
    private static function decide(array $rules, string $path): bool
    {
        $best = null;
        $bestLength = -1;
        $decoded = rawurldecode($path);

        foreach ($rules as $rule) {
            $pattern = rawurldecode($rule['pattern']);
            $anchored = str_ends_with($pattern, '$');
            $regex = '#^'.str_replace('\*', '.*', preg_quote($anchored ? substr($pattern, 0, -1) : $pattern, '#')).($anchored ? '$' : '').'#u';

            if (! @preg_match($regex, $decoded)) {
                continue;
            }

            $length = strlen($rule['pattern']);

            if ($length > $bestLength || ($length === $bestLength && $rule['allow'])) {
                $best = $rule['allow'];
                $bestLength = $length;
            }
        }

        return $best ?? true;
    }
}
