<?php

namespace vaersaagod\parrot\transport;

use JsonException;

/**
 * Sends a report to the hub: a site's to POST /api/v1/reports, a server's
 * from the server reporter to POST /api/v1/server-reports.
 *
 * The lists (composer.packages, server.dpkg.packages, server.php_fpm.versions,
 * server.nginx.files, server.crontab.files and server.supervisor.files) are
 * large or rarely change, so the report first
 * goes without them; their hashes are always included. When the hub doesn't
 * know a hash it answers 200 {"need": ["composer", "dpkg"]}, and the report
 * is sent again with those lists. A report that was stored is answered 202 {"report_id": 123}.
 *
 * Plain PHP with no Craft dependencies, so the server reporter can use it.
 *
 * @author Værsågod
 * @since 1.0.0
 */
class Sender
{
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The lists the hub can ask for
     */
    public const LISTS = ['composer', 'dpkg', 'php_fpm', 'nginx', 'crontab', 'supervisor'];

    /**
     * @var array<string, string> How the console names each list
     */
    public const LIST_NAMES = [
        'composer' => 'the Composer package list',
        'dpkg' => 'the Debian package list',
        'php_fpm' => 'the PHP-FPM settings',
        'nginx' => 'the nginx configuration',
        'crontab' => 'the scheduled jobs (/etc/crontab)',
        'supervisor' => 'the Supervisor daemons',
    ];

    // Private Properties
    // =========================================================================

    /**
     * @var Transport
     */
    private Transport $_transport;

    /**
     * @var string
     */
    private string $_endpoint;

    /**
     * @var Signer
     */
    private Signer $_signer;

    // Public Methods
    // =========================================================================

    /**
     * @param Transport $transport
     * @param string $hubUrl The hub's base URL, e.g. https://tortuga.example.com
     * @param Signer $signer
     * @param string $path The endpoint's path on the hub
     */
    public function __construct(Transport $transport, string $hubUrl, Signer $signer, string $path = '/api/v1/reports')
    {
        $this->_transport = $transport;
        $this->_endpoint = rtrim($hubUrl, '/') . $path;
        $this->_signer = $signer;
    }

    /**
     * Sends the report, with the package lists only if the hub asks for them.
     *
     * @param array<string, mixed> $report The full report, with the lists
     * @return array{report_id: int, lists: string[]} The hub's id for the report, and the lists that were sent
     * @throws HubException if the report could not be delivered
     * @throws JsonException
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function send(array $report): array
    {
        $answer = $this->_post(self::withoutLists($report, self::LISTS));

        if (!isset($answer['need'])) {
            return ['report_id' => $answer['report_id'], 'lists' => []];
        }

        $need = $answer['need'];
        $unknown = array_diff($need, self::LISTS);

        if ($unknown !== []) {
            throw new HubException('The hub asked for lists this version of the plugin cannot send: ' . implode(', ', $unknown) . '.');
        }

        $answer = $this->_post(self::withoutLists($report, array_diff(self::LISTS, $need)));

        if (isset($answer['need'])) {
            throw new HubException('The hub asked for these lists again after they were sent: ' . implode(', ', $answer['need']) . '.');
        }

        return ['report_id' => $answer['report_id'], 'lists' => array_values($need)];
    }

    /**
     * The lists, named for the console: "the Debian package list and the
     * nginx configuration".
     *
     * @param string[] $lists Names from LISTS
     * @return string
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function describeLists(array $lists): string
    {
        $names = array_map(fn(string $list) => self::LIST_NAMES[$list] ?? $list, array_values($lists));
        $last = array_pop($names);

        return $names === [] ? (string)$last : implode(', ', $names) . " and $last";
    }

    /**
     * The report without the given package lists. Their hashes stay.
     *
     * @param array<string, mixed> $report
     * @param string[] $lists Names from LISTS
     * @return array<string, mixed>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public static function withoutLists(array $report, array $lists): array
    {
        if (in_array('composer', $lists, true)) {
            unset($report['data']['composer']['packages']);
        }

        if (in_array('dpkg', $lists, true)) {
            unset($report['data']['server']['dpkg']['packages']);
        }

        if (in_array('php_fpm', $lists, true)) {
            unset($report['data']['server']['php_fpm']['versions']);
        }

        if (in_array('nginx', $lists, true)) {
            unset($report['data']['server']['nginx']['files']);
        }

        if (in_array('crontab', $lists, true)) {
            unset($report['data']['server']['crontab']['files']);
        }

        if (in_array('supervisor', $lists, true)) {
            unset($report['data']['server']['supervisor']['files']);
        }

        return $report;
    }

    // Private Methods
    // =========================================================================

    /**
     * Posts one signed request.
     *
     * @param array<string, mixed> $report
     * @return array{report_id: int}|array{need: string[]}
     * @throws HubException
     * @throws JsonException
     */
    private function _post(array $report): array
    {
        $body = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        $response = $this->_transport->post($this->_endpoint, [
            // Without it, Laravel answers validation errors with a redirect
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ] + $this->_signer->headers($body), $body);

        $status = $response->status;
        $answer = json_decode($response->body, true);
        $answer = is_array($answer) ? $answer : [];

        if ($status === 202 && is_int($answer['report_id'] ?? null)) {
            return ['report_id' => $answer['report_id']];
        }

        if ($status === 200 && is_array($answer['need'] ?? null) && $answer['need'] !== []) {
            return ['need' => array_values(array_map('strval', $answer['need']))];
        }

        throw new HubException($this->_describe($status, $answer, $response), $status);
    }

    /**
     * Explains a response that is neither a stored report nor a request for lists.
     *
     * @param int $status
     * @param array<mixed> $answer The decoded JSON body, or [] if it was not JSON
     * @param TransportResponse $response
     * @return string
     */
    private function _describe(int $status, array $answer, TransportResponse $response): string
    {
        $message = is_string($answer['message'] ?? null) ? mb_substr($answer['message'], 0, 500) : null;

        if ($status >= 300 && $status < 400) {
            return "The hub answered with a redirect to {$response->location}. Check TORTUGA_URL: it should be the hub's address (https://), with no path.";
        }

        if ($status >= 200 && $status < 300) {
            return "The hub's answer ({$status}) was not what this plugin expects. Check that TORTUGA_URL is the Tortuga hub.";
        }

        return match ($status) {
            401 => 'The hub refused the report: ' . ($message ?? 'not authorized.'),
            404 => "There is no Tortuga hub at {$this->_endpoint}. Check TORTUGA_URL.",
            422 => 'The hub found the report invalid: ' . $this->_validationErrors($answer, $message),
            429 => 'The hub is turning away reports from this server for now (too many requests). Try again in a minute.',
            default => "The hub answered {$status}" . ($message !== null ? ": {$message}" : '.'),
        };
    }

    /**
     * The first few of Laravel's validation messages.
     *
     * @param array<mixed> $answer
     * @param string|null $message
     * @return string
     */
    private function _validationErrors(array $answer, ?string $message): string
    {
        $errors = [];

        foreach ((array)($answer['errors'] ?? []) as $messages) {
            foreach ((array)$messages as $error) {
                if (is_string($error)) {
                    $errors[] = $error;
                }
            }
        }

        if ($errors === []) {
            return $message ?? 'no details were given.';
        }

        $more = count($errors) - 5;

        return implode(' ', array_slice($errors, 0, 5)) . ($more > 0 ? " (and {$more} more)" : '');
    }
}
