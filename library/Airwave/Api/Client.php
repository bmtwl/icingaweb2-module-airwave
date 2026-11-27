<?php

namespace Icinga\Module\Airwave\Api;

use Icinga\Module\Airwave\Settings;
use RuntimeException;
use SimpleXMLElement;

/**
 * AirWave XML API client (form login + session cookie, php-curl).
 *
 * Endpoints used: LOGIN, amp_stats.xml, folder_list.xml, ap_list.xml,
 * ap_detail.xml, client_search.xml, client_detail.xml. Read-only by design.
 */
class Client
{
    const SESSION_COOKIE = 'MercuryAuthHandlerCookie_AMPAuth';

    /** @var string */
    protected $baseUrl;

    /** @var string */
    protected $username;

    /** @var string */
    protected $password;

    /** @var resource|\CurlHandle|null */
    protected $curl;

    /** @var bool */
    protected $loggedIn = false;

    /** @var ?string X-BISCOTTI token from the login response (AirWave CSRF protection) */
    protected $token;

    /** @var array lowercased response headers of the last request */
    protected $responseHeaders = [];

    /** @var int */
    public $requests = 0;

    /** @var int */
    public $bytes = 0;

    public function __construct(?string $baseUrl = null, ?array $credentials = null)
    {
        foreach (['curl', 'simplexml'] as $ext) {
            if (! extension_loaded($ext)) {
                throw new RuntimeException("php-$ext is required");
            }
        }
        $this->baseUrl = $baseUrl ?? Settings::baseUrl();
        $credentials = $credentials ?? self::loadCredentials(Settings::credentialsFile());
        $this->username = $credentials['username'];
        $this->password = $credentials['password'];
    }

    /**
     * Plain KEY=VALUE file, never shell-sourced. Must not be group/world readable.
     *
     * @return array{username: string, password: string}
     */
    public static function loadCredentials(string $file): array
    {
        if (! is_readable($file)) {
            throw new RuntimeException("Credentials file $file is not readable by " . get_current_user()
                . ' (uid ' . getmyuid() . ')');
        }
        $perms = fileperms($file);
        if ($perms !== false && ($perms & 0077) !== 0) {
            throw new RuntimeException("Credentials file $file must not be accessible by group or others (chmod 0600)");
        }
        $values = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (strpos($line, 'export ') === 0) {
                $line = ltrim(substr($line, 7));
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $val = trim(substr($line, $pos + 1));
            $len = strlen($val);
            if ($len >= 2 && ($val[0] === '"' || $val[0] === "'") && $val[$len - 1] === $val[0]) {
                $val = substr($val, 1, -1);
            }
            $values[trim(substr($line, 0, $pos))] = $val;
        }
        if (empty($values['AIRWAVE_USERNAME']) || empty($values['AIRWAVE_PASSWORD'])) {
            throw new RuntimeException("$file must define AIRWAVE_USERNAME and AIRWAVE_PASSWORD");
        }

        return ['username' => $values['AIRWAVE_USERNAME'], 'password' => $values['AIRWAVE_PASSWORD']];
    }

    protected function curl()
    {
        if ($this->curl === null) {
            $this->curl = curl_init();
        }

        return $this->curl;
    }

    public function login(): void
    {
        // fresh cookie jar and token on every login
        $this->close();
        [$status, $body] = $this->http('POST', 'LOGIN', [
            'credential_0' => $this->username,
            'credential_1' => $this->password,
            'login'        => 'Log In',
            'destination'  => '/',
            'next_action'  => '',
        ]);
        if (! $this->hasSessionCookie()) {
            throw new ApiException('AirWave login failed (no session cookie; check credentials)', $status, self::safe($body));
        }
        $this->token = $this->responseHeaders['x-biscotti'] ?? null;
        $this->loggedIn = true;
    }

    public function close(): void
    {
        if ($this->curl !== null) {
            curl_close($this->curl);
            $this->curl = null;
        }
        $this->loggedIn = false;
        $this->token = null;
    }

    /**
     * GET an XML endpoint. An expired or rejected session (login page,
     * HTTP 401/403) is re-established once.
     */
    public function xml(string $endpoint, array $query = []): SimpleXMLElement
    {
        if ($query) {
            $endpoint .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $lastError = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if (! $this->loggedIn) {
                $this->login();
            }
            try {
                [$status, $body] = $this->http('GET', $endpoint);
            } catch (ApiException $e) {
                if ($e->httpCode === 401 || $e->httpCode === 403) {
                    $lastError = $e;
                    $this->loggedIn = false;
                    continue;
                }
                throw $e;
            }
            if ($this->looksLoggedOut($body)) {
                $this->loggedIn = false;
                continue;
            }

            return $this->decode($endpoint, $status, $body);
        }

        throw $lastError ?? new ApiException("AirWave keeps rejecting the session for $endpoint", 0);
    }

    protected function looksLoggedOut(string $body): bool
    {
        if (! $this->hasSessionCookie()) {
            return true;
        }
        $head = ltrim(substr($body, 0, 2048));

        return stripos($head, '<html') !== false && stripos($body, 'credential_0') !== false;
    }

    protected function decode(string $endpoint, int $status, string $body): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body);
        $errors = array_map(function ($e) {
            return trim($e->message);
        }, libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw new ApiException("$endpoint: invalid XML: " . implode('; ', $errors), $status, self::safe($body));
        }
        $messages = [];
        foreach ($xml->xpath('//*[local-name()="error"]') ?: [] as $error) {
            if (($m = trim((string) $error)) !== '') {
                $messages[] = $m;
            }
        }
        if ($messages) {
            throw new ApiException("$endpoint: AirWave error: " . implode('; ', $messages), $status, self::safe($body));
        }

        return $xml;
    }

    /** @return array{0: int, 1: string} */
    protected function http(string $method, string $endpoint, array $form = []): array
    {
        $ch = $this->curl();
        $headers = [];
        if ($this->token !== null && $endpoint !== 'LOGIN') {
            $headers[] = 'X-BISCOTTI: ' . $this->token;
        }
        $this->responseHeaders = [];
        $options = [
            CURLOPT_URL             => $this->baseUrl . '/' . ltrim($endpoint, '/'),
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 5,
            CURLOPT_CONNECTTIMEOUT  => min(15, Settings::requestTimeout()),
            CURLOPT_TIMEOUT         => Settings::requestTimeout(),
            CURLOPT_USERAGENT       => 'icingaweb2-module-airwave/0.3',
            CURLOPT_COOKIEFILE      => '',
            CURLOPT_HTTPHEADER      => $headers,
            CURLOPT_HEADERFUNCTION  => function ($ch, $line) {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $this->responseHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER  => Settings::tlsVerify(),
            CURLOPT_SSL_VERIFYHOST  => Settings::tlsVerify() ? 2 : 0,
        ];
        if (Settings::tlsVerify() && Settings::caFile()) {
            $options[CURLOPT_CAINFO] = Settings::caFile();
        }
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
        } else {
            $options[CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $this->requests++;
        if ($body === false) {
            throw new ApiException("$method $endpoint: " . curl_error($ch));
        }
        $this->bytes += strlen($body);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 400) {
            throw new ApiException("$method $endpoint: HTTP $status", $status, self::safe($body));
        }

        return [$status, $body];
    }

    protected function hasSessionCookie(): bool
    {
        if ($this->curl === null) {
            return false;
        }
        foreach ((array) curl_getinfo($this->curl, CURLINFO_COOKIELIST) as $cookie) {
            if (strpos($cookie, self::SESSION_COOKIE) !== false) {
                return true;
            }
        }

        return false;
    }

    protected static function safe(string $body): string
    {
        return substr(preg_replace('/credential_[01]=[^&\s"]*/', 'credential=[REDACTED]', $body) ?? '', 0, 2048);
    }
}
