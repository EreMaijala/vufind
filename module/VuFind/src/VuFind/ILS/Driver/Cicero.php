<?php

/**
 * VuFind Driver for Systematic Cicero.
 *
 * PHP version 8
 *
 * Copyright (C) The National Library of Finland 2026.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, see
 * <https://www.gnu.org/licenses/>.
 *
 * @category VuFind
 * @package  ILS_Drivers
 * @author   Ere Maijala <ere.maijala@helsinki.fi>
 * @license  http://opensource.org/licenses/gpl-2.0.php GNU General Public License
 * @link     https://vufind.org/wiki/development:plugins:ils_drivers Wiki
 */

namespace VuFind\ILS\Driver;

use Closure;
use Exception;
use Psr\Log\LoggerAwareInterface;
use VuFind\Cache\CacheTrait;
use VuFind\Exception\ILS as ILSException;
use VuFind\Http\GuzzleServiceAwareInterface;
use VuFind\Http\GuzzleServiceAwareTrait;
use VuFind\I18n\Translator\TranslatorAwareInterface;
use VuFind\I18n\Translator\TranslatorAwareTrait;
use VuFind\ILS\Logic\AvailabilityStatus;
use VuFind\ILS\Logic\OnlinePaymentTrait;
use VuFind\Log\LoggerAwareTrait;
use VuFind\Service\CurrencyFormatter;

use function count;
use function is_array;
use function is_string;
use function strlen;

/**
 * VuFind Driver for Systematic Cicero.
 *
 * @category VuFind
 * @package  ILS_Drivers
 * @author   Ere Maijala <ere.maijala@helsinki.fi>
 * @license  http://opensource.org/licenses/gpl-2.0.php GNU General Public License
 * @link     https://vufind.org/wiki/development:plugins:ils_drivers Wiki
 */
class Cicero extends \VuFind\ILS\Driver\AbstractBase implements
    GuzzleServiceAwareInterface,
    TranslatorAwareInterface,
    LoggerAwareInterface
{
    use GuzzleServiceAwareTrait;
    use TranslatorAwareTrait;
    use LoggerAwareTrait;
    use CacheTrait;
    use OnlinePaymentTrait {
        fineIsPayable as fineIsPayableBase;
        fineBlocksPayment as fineBlocksPaymentBase;
    }

    /**
     * Session cache.
     *
     * @var \Laminas\Session\Container
     */
    protected $sessionCache;

    /**
     * API base URL.
     *
     * @var string
     */
    protected string $baseUrl;

    /**
     * Agency ID.
     *
     * @var string
     */
    protected string $agencyId;

    /**
     * API client username.
     *
     * @var string
     */
    protected string $username;

    /**
     * API client password.
     *
     * @var string
     */
    protected string $password;

    /**
     * Translation prefix.
     *
     * @var string
     */
    protected string $translationPrefix;

    protected $itemStatusMappings = [
        'AVAILABLE' => 'Available',
        'UNAVAILABLE' => 'Not Available',
        'LENDOUT' => 'Charged',
        'READY_FOR_PICKUP' => 'On Holdshelf',
        'ORDERED' => 'Ordered',
        'IN_TRANSIT' => 'In Transit',
        'DISCARDED' => 'Missing',
    ];

    /**
     * Constructor.
     *
     * @param \VuFind\Date\Converter $dateConverter     Date converter object
     * @param callable               $sessionFactory    Factory function returning
     * SessionContainer object
     * @param CurrencyFormatter      $currencyFormatter Currency formatter
     */
    public function __construct(
        protected \VuFind\Date\Converter $dateConverter,
        protected Closure $sessionFactory,
        protected CurrencyFormatter $currencyFormatter
    ) {
        $this->dateConverter = $dateConverter;
        $this->sessionFactory = $sessionFactory;
        $this->currencyFormatter = $currencyFormatter;
    }

    /**
     * Initialize the driver.
     *
     * Validate configuration and perform all resource-intensive tasks needed to make the driver active.
     *
     * @throws ILSException
     * @return void
     */
    public function init()
    {
        // Validate configuration:
        $required = ['host', 'agencyId', 'username', 'password'];
        foreach ($required as $current) {
            if (!($this->config['Catalog'][$current] ?? null)) {
                throw new ILSException("Missing Catalog/{$current} config setting.");
            }
        }

        $this->baseUrl = $this->config['Catalog']['host'];
        $this->agencyId = $this->config['Catalog']['agencyId'];
        $this->username = $this->config['Catalog']['username'];
        $this->password = $this->config['Catalog']['password'];

        $this->translationPrefix = ($this->config['Catalog']['translationPrefix'] ?? '');

        if ($mappings = $this->config['ItemStatusMappings'] ?? []) {
            $this->itemStatusMappings = array_merge($this->itemStatusMappings, $mappings);
        }

        // Init session cache for session-specific data
        $namespace = md5($this->config['Catalog']['host']);
        $factory = $this->sessionFactory;
        $this->sessionCache = $factory($namespace);
    }

    /**
     * Method to ensure uniform cache keys for cached VuFind objects.
     *
     * @param string|null $suffix Optional suffix that will get appended to the object class name calling getCacheKey()
     *
     * @return string
     */
    protected function getCacheKey($suffix = null)
    {
        return 'Cicero-' . md5($this->baseUrl . '/' . $this->agencyId . $suffix);
    }

    /**
     * Get Status.
     *
     * This is responsible for retrieving the status information of a certain
     * record.
     *
     * @param string $id The record id to retrieve the holdings for
     *
     * @return array An associative array with the following keys:
     * id, availability (boolean), status, location, reserve, callnumber.
     */
    public function getStatus($id)
    {
        $holdings = $this->getItemStatusesForBiblio($id);
        return $holdings['holdings'];
    }

    /**
     * Get Statuses.
     *
     * This is responsible for retrieving the status information for a
     * collection of records.
     *
     * @param array $ids The array of record ids to retrieve the status for
     *
     * @return mixed     An array of getStatus() return values on success.
     */
    public function getStatuses($ids)
    {
        $items = [];
        foreach ($ids as $id) {
            $holdings = $this->getItemStatusesForBiblio($id);
            $items[] = $holdings['holdings'];
        }
        return $items;
    }

    /**
     * Get Holding.
     *
     * This is responsible for retrieving the holding information of a certain
     * record.
     *
     * @param string $id      The record id to retrieve the holdings for
     * @param array  $patron  Patron data
     * @param array  $options Extra options
     *
     * @throws ILSException
     * @return array         On success, an associative array with the following
     * keys: id, availability (boolean), status, location, reserve, callnumber,
     * duedate, number, barcode.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getHolding($id, ?array $patron = null, array $options = [])
    {
        return $this->getItemStatusesForBiblio($id, $patron, $options);
    }

    /**
     * Get Purchase History.
     *
     * This is responsible for retrieving the acquisitions history data for the
     * specific record (usually recently received issues of a serial).
     *
     * @param string $id The record id to retrieve the info for
     *
     * @return mixed     An array with the acquisitions data on success.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getPurchaseHistory($id)
    {
        return [];
    }

    /**
     * Public Function which retrieves renew, hold and cancel settings from the
     * driver ini file.
     *
     * @param string $function The name of the feature to be checked
     * @param array  $params   Optional feature-specific parameters (array)
     *
     * @return array An array with key-value pairs.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getConfig($function, $params = [])
    {
        return $this->config[$function] ?? false;
    }

    /**
     * Get Item Statuses.
     *
     * This is responsible for retrieving the status information of a certain
     * record.
     *
     * @param string $id      The record id to retrieve the holdings for
     * @param array  $patron  Patron information, if available
     * @param array  $options Extra options
     *
     * @return array On success an array with the key "total" containing the total
     * number of items for the given bib id, and the key "holdings" containing an
     * array of holding information each one with these keys:
     * id, availability (boolean), status, location, reserve, callnumber.
     */
    protected function getItemStatusesForBiblio($id, $patron = null, array $options = [])
    {
        // Prepare result array with default values. If no API result can be received
        // these will be returned.
        $results = ['total' => 0, 'holdings' => []];

        $requestParams = [
            'path' => [
                'external', $this->agencyId, 'catalog', 'holdings', 'v6',
            ],
            'errors' => true,
            'query' => [
                'recordid' => $id,
            ],
        ];
        $result = $this->makeRequest($requestParams);
        if (404 == $result['code']) {
            return $results;
        }
        if (200 != $result['code']) {
            throw new ILSException('Problem with Cicero API.');
        }

        $record = $result['data'][0] ?? [];
        $holdable = $record['reservable'] ?? false;
        foreach ($record['holdings'] ?? [] as $holding) {
            $location = $this->formatLocation($holding);
            $number = $this->formatCopyNumber($holding);

            foreach ($holding['materials'] ?? [] as $item) {
                $returnDate = $item['returnDate'] ?? null;
                $duedate = $returnDate ? $this->dateConverter->convertToDisplayDate('Y-m-d', $returnDate) : null;
                $ciceroStatus = $item['materialStateHolding'] ?? '';
                $status = $this->itemStatusMappings[$ciceroStatus] ?? $ciceroStatus;
                $entry = [
                    'id' => $id,
                    'item_id' => $item['itemNumber'] ?? '',
                    'location' => $location,
                    'availability' => new AvailabilityStatus($item['available'] ?? false, $status),
                    'status_array' => [$status],
                    'reserve' => 'N',
                    'callnumber' => $item['periodical']['displayText'] ?? '',
                    'duedate' => $duedate,
                    'number' => $number,
                    'is_holdable' => $holdable,
                ];
                $results['holdings'][] = $entry;
                ++$results['total'];
            }
        }

        return $results;
    }

    /**
     * Make Request.
     *
     * Makes a request to the REST API
     *
     * @param string|array $request Either a path as string or non-keyed array of path elements, or a keyed array of
     * request parameters:
     *
     * path     String or array of values to embed in the URL path. String is taken
     *          as is, array elements are url-encoded.
     * method   HTTP method (default is GET)
     * query    URL parameters (optional)
     * json     JSON request as a PHP array
     * headers  Headers
     * errors   If true, return errors instead of raising an exception
     *
     * @return array
     * @throws ILSException
     */
    protected function makeRequest(string|array $request): array
    {
        // Set up the request
        $apiUrl = $this->config['Catalog']['host'] . '/';

        // Handle the simple case of just a path in $request:
        if (is_string($request) || !isset($request['path'])) {
            $request = [
                'path' => $request,
            ];
        }

        if (is_array($request['path'])) {
            $apiUrl .= implode('/', array_map('urlencode', $request['path']));
        } else {
            $apiUrl .= $request['path'];
        }

        $headers = [
            'Content-Type' => 'application/json',
            'X-Session' => $this->getSessionKey(),
            ...($request['headers'] ?? []),
        ];

        // Add params:
        if (!empty($request['query'])) {
            $apiUrl .= (str_contains($apiUrl, '?') ? '&' : '?') . http_build_query($request['query']);
        }

        $timeout = $this->config['Catalog']['http_timeout'] ?? 30;
        $method = $request['method'] ?? 'GET';

        // Send request and retrieve response:
        $startTime = microtime(true);
        $client = $this->guzzleService->createGuzzleClient($apiUrl, $timeout);
        $body = isset($request['json']) ? json_encode($request['json']) : '';
        $options = [
            'body' => $body,
            'headers' => [
                'Content-Length' => (string)strlen($body),
                ...$headers,
            ],
        ];
        try {
            $response = $client->request($method, $apiUrl, $options);
        } catch (Exception $e) {
            $this->logError("$method request for '$apiUrl' failed: " . (string)$e);
            throw new ILSException('Problem with Cicero REST API.');
        }

        // If we get a 401, we need to renew the session key and try again:
        if ($response->getStatusCode() == 401) {
            $options['headers']['X-Session'] = $this->getSessionKey(true);
            try {
                $response = $client->request($method, $apiUrl, $options);
            } catch (\Exception $e) {
                $this->logError("$method request for '$apiUrl' failed: " . (string)$e);
                throw new ILSException('Problem with Cicero REST API.');
            }
        }

        $result = $response->getBody()->getContents();

        $this->debug(
            '[' . round(microtime(true) - $startTime, 4) . 's]'
            . " $method request $apiUrl" . PHP_EOL . 'response: ' . PHP_EOL
            . $result
        );

        // Handle errors as complete failures only if the API call didn't return valid JSON that the caller can handle:
        $decodedResult = json_decode($result, true);
        $statusCode = $response->getStatusCode();
        if (!($request['errors'] ?? false) && ($statusCode < 200 || $statusCode > 299) && null === $decodedResult) {
            $this->logError(
                "$method request for '$apiUrl' with contents '$body' failed: "
                . $response->getStatusCode() . ': ' . $response->getReasonPhrase()
                . ", response content: $result"
            );
            throw new ILSException('Problem with Cicero REST API.');
        }

        return [
            'data' => $decodedResult,
            'code' => (int)$response->getStatusCode(),
            'headers' => $response->getHeaders(),
        ];
    }

    /**
     * Get a new or cached session key.
     *
     * @param bool $renew Force renewal of token
     *
     * @return string
     */
    protected function getSessionKey(bool $renew = false): string
    {
        $cacheKey = 'auth';

        if (!$renew) {
            if ($sessionKey = $this->getCachedData($cacheKey)) {
                return $sessionKey;
            }
        }

        $url = $this->baseUrl . '/external/v1/' . urlencode($this->agencyId) . '/authentication/login';

        try {
            $response = $this->guzzleService->post(
                $url,
                json_encode([
                    'username' => $this->username,
                    'password' => $this->password,
                ]),
                'application/json',
            );
        } catch (Exception $exception) {
            $this->logError("POST request for '$url' failed: " . (string)$exception);
            throw new ILSException('Problem with Cicero REST API');
        }

        if ($response->getStatusCode() !== 200) {
            $errorMessage = "Error while getting session token from '$url' (status code "
                . $response->getStatusCode() . '): ' . $response->getBody();
            $this->logError($errorMessage);
            throw new ILSException('Problem getting session token: Bad status code returned');
        }
        if (
            !($data = json_decode($response->getBody()->getContents(), true))
            || !($sessionKey = $data['sessionKey'] ?? null)
        ) {
            $errorMessage = "Could not parse session key from '$url' (status code " . $response->getStatusCode()
                . '): ' . $response->getBody();
            $this->logError($errorMessage);
            throw new ILSException('Problem getting session token: Bad status code returned');
        }

        // Store the session key for one hour:
        $this->putCachedData($cacheKey, $sessionKey, 3600);

        return $sessionKey;
    }

    /**
     * Get translated string from a plain string and default value.
     *
     * @param string $str     String
     * @param string $default Default text
     *
     * @return string
     */
    protected function getTranslatedString(string $str, ?string $default): string
    {
        return $this->translate($this->translationPrefix . $str, default: $default ?? $str);
    }

    /**
     * Format a location string.
     *
     * @param array $holding Holdings record
     *
     * @return string
     */
    protected function formatLocation(array $holding): string
    {
        return $this->formatPlaceholderString(
            $holding,
            $this->config['Holdings']['locationFormat'] ?? ['{location}']
        );
    }

    /**
     * Format a copy number string.
     *
     * @param array $holding Holdings record
     *
     * @return string
     */
    protected function formatCopyNumber(array $holding): string
    {
        return $this->formatPlaceholderString(
            $holding,
            $this->config['Holdings']['copyNumberFormat'] ?? []
        );
    }

    /**
     * Format a location string.
     *
     * @param array $holding Holdings record
     * @param array $format  Format specification
     *
     * @return string
     */
    protected function formatPlaceholderString(array $holding, array $format): string
    {
        $resultParts = [];
        // Loop through format and collect all non-empty pieces:
        foreach ($format as $element) {
            if (!preg_match('/(.*)\{(.+)\}(.*)/', $element, $matches)) {
                $this->logWarning("Could not parse format '$element'");
                continue;
            }
            [, $prefix, $type, $suffix] = $matches;
            $id = $holding[$type][$type . 'Id'] ?? null;
            $value = $id ? $this->getTranslatedString($id, $holding[$type]['title'] ?? null) : '';
            if ('' === $value) {
                continue;
            }
            $resultParts[] = [
                $prefix,
                $value,
                $suffix,
            ];
        }
        if (!$resultParts) {
            return '';
        }

        // Remove prefix from first entry:
        $resultParts[0][0] = '';
        // Remove suffix from last entry:
        $resultParts[count($resultParts) - 1][2] = '';

        $result = '';
        foreach ($resultParts as $resultPart) {
            $result .= implode('', $resultPart);
        }
        return $result;
    }
}
