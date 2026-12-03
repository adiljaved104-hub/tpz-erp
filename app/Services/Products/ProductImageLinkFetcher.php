<?php

namespace App\Services\Products;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

class ProductImageLinkFetcher
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function fetch(string $url): string
    {
        $host = $this->host($url);
        $addresses = $this->addresses($host);
        if (! $addresses) {
            $this->invalid();
        }
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                || IpUtils::checkIp($address, ['0.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'])) {
                $this->invalid();
            }
        }
        // Connect only to a validated IPv4 address. DNS cannot change between validation and connection.
        $bytes = $this->download($url, $host, $addresses[0]);
        $file = tmpfile();
        try {
            if ($file === false || fwrite($file, $bytes) !== strlen($bytes)) {
                $this->invalid();
            }

            return app(ProductImageService::class)->normalize(new UploadedFile(stream_get_meta_data($file)['uri'], 'image', test: true));
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    public function host(string $url): string
    {
        $parts = parse_url($url);
        if (strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || ! $parts || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)
            || ! preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/i', $parts['host'] ?? '')
            || preg_match('/(?:^|\.)(localhost|local|internal|lan|test|invalid|example|onion)\z/i', $parts['host'])) {
            $this->invalid();
        }

        return strtolower($parts['host']);
    }

    protected function addresses(string $host): array
    {
        return @gethostbynamel($host) ?: [];
    }

    protected function download(string $url, string $host, string $address): string
    {
        $curl = curl_init($url);
        $bytes = '';
        $headers = 0;
        try {
            curl_setopt_array($curl, $this->options($host, $address, $bytes, $headers));
            if (curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200
                || ! in_array(strtolower(trim(explode(';', (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE))[0])), ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $this->invalid();
            }

            return $bytes;
        } finally {
            curl_close($curl);
        }
    }

    protected function options(string $host, string $address, string &$bytes, int &$headers): array
    {
        return [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => [$host.':443:'.$address],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: image/jpeg,image/png,image/webp', 'Accept-Encoding: identity'],
            CURLOPT_HEADERFUNCTION => function ($handle, string $header) use (&$headers): int {
                $headers += strlen($header);

                return $headers <= 32768 ? strlen($header) : 0;
            },
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$bytes): int {
                if (strlen($bytes) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $bytes .= $chunk;

                return strlen($chunk);
            },
        ];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['image_link' => 'Use a direct public HTTPS JPG, PNG or WebP link (5 MB maximum). Redirects and internal addresses are blocked.']);
    }
}
