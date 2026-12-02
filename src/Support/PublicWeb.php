<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Symfony\Component\HttpFoundation\IpUtils;

class PublicWeb
{
    public const URL_LIMIT = 2048;

    /** @return array{url: string, type: string, body: string}|null */
    public function get(string $url, string $accept, int $limit, float $deadline, bool $partial = false): ?array
    {
        for ($hop = 0; $hop <= 3; $hop++) {
            $target = $this->target($url);
            if ($target === null || ! function_exists('curl_init') || microtime(true) >= $deadline) {
                return null;
            }

            $host = $target['host'];
            $records = @dns_get_record($host.'.', DNS_A | DNS_AAAA);
            $addresses = [];
            foreach ($records ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if ($ip === null) {
                    continue;
                }
                if (! $this->publicAddress($ip)) {
                    return null;
                }
                $addresses[] = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            }
            $timeout = (int) (($deadline - microtime(true)) * 1000);
            if ($addresses === [] || $timeout <= 0) {
                return null;
            }

            $body = $location = '';
            $truncated = false;
            $curl = curl_init($url);
            if ($curl === false) {
                return null;
            }
            $protocols = defined('CURLOPT_PROTOCOLS_STR')
                ? [CURLOPT_PROTOCOLS_STR => 'http,https'] : [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
            $configured = curl_setopt_array($curl, $protocols + [
                CURLOPT_PROXY => '',
                CURLOPT_RESOLVE => [$host.':'.$target['port'].':'.implode(',', array_unique($addresses))],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => min($timeout, 900),
                CURLOPT_TIMEOUT_MS => $timeout,
                CURLOPT_ACCEPT_ENCODING => '',
                CURLOPT_USERAGENT => 'InnerThreads-LinkPreview/1.0',
                CURLOPT_HTTPHEADER => ['Accept: '.$accept],
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                    if (str_starts_with($line, 'HTTP/')) {
                        $location = '';
                    } elseif (strncasecmp($line, 'Location:', 9) === 0) {
                        $location = trim(substr($line, 9));
                    }

                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$truncated, $limit): int {
                    $remaining = $limit - strlen($body);
                    if (strlen($chunk) > $remaining) {
                        $body .= substr($chunk, 0, $remaining);
                        $truncated = true;

                        return 0;
                    }
                    $body .= $chunk;

                    return strlen($chunk);
                },
            ]);
            if (! $configured) {
                return null;
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $type = strtolower(trim(explode(';', (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE), 2)[0]));
            unset($curl);

            if (in_array($status, [301, 302, 303, 307, 308], true) && $location !== '') {
                $url = self::resolve($url, $location);
                if ($url === null) {
                    return null;
                }
                continue;
            }

            return $status === 200 && ($ok || ($partial && $truncated)) && $body !== ''
                ? ['url' => $url, 'type' => $type, 'body' => $body] : null;
        }

        return null;
    }

    public static function resolve(string $base, string $relative): ?string
    {
        if ($relative === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $relative)) {
            return null;
        }

        try {
            return (string) UriResolver::resolve(new Uri($base), new Uri($relative));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return array{host: string, port: int}|null */
    private function target(string $url): ?array
    {
        if (strlen($url) > self::URL_LIMIT || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $scheme === 'https' ? 443 : 80;
        if (! in_array($scheme, ['http', 'https'], true) || ($parts['port'] ?? $port) !== $port
            || isset($parts['user']) || isset($parts['pass'])
            || strlen($host) > 253 || ! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}\z/', $host)
            || preg_match('/\.(?:localhost|local|internal|test|invalid|onion|lan|arpa)\z/', $host)) {
            return null;
        }

        return ['host' => $host, 'port' => $port];
    }

    private function publicAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ! IpUtils::checkIp($ip, [
                '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
                '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
                '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
                '203.0.113.0/24', '224.0.0.0/3',
            ]);
        }

        return IpUtils::checkIp($ip, '2000::/3')
            && ! IpUtils::checkIp($ip, ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20']);
    }
}
