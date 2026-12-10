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
use VuFind\Date\DateException;
use VuFind\Exception\ILS as ILSException;
use VuFind\Http\GuzzleServiceAwareInterface;
use VuFind\Http\GuzzleServiceAwareTrait;
use VuFind\I18n\HasSorterInterface;
use VuFind\I18n\HasSorterTrait;
use VuFind\I18n\Translator\TranslatorAwareInterface;
use VuFind\I18n\Translator\TranslatorAwareTrait;
use VuFind\ILS\Logic\AvailabilityStatus;
use VuFind\ILS\Logic\OnlinePaymentTrait;
use VuFind\Log\LoggerAwareTrait;
use VuFind\Service\CurrencyFormatter;

use function count;
use function in_array;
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
    LoggerAwareInterface,
    HasSorterInterface
{
    use GuzzleServiceAwareTrait;
    use TranslatorAwareTrait;
    use LoggerAwareTrait;
    use CacheTrait;
    use OnlinePaymentTrait {
        fineIsPayable as fineIsPayableBase;
        fineBlocksPayment as fineBlocksPaymentBase;
    }
    use HasSorterTrait;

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

    /**
     * Mappings to VuFind item statuses.
     *
     * @var array
     */
    protected array $itemStatusMappings = [
        'AVAILABLE' => 'Available',
        'UNAVAILABLE' => 'Not Available',
        'LENDOUT' => 'Charged',
        'READY_FOR_PICKUP' => 'On Holdshelf',
        'ORDERED' => 'Ordered',
        'IN_TRANSIT' => 'In Transit',
        'DISCARDED' => 'Missing',
    ];

    /**
     * Mappings from patron block codes to VuFind strings.
     *
     * Default is 'ILSMessages::checkout_block'.
     *
     * @var array
     */
    protected array $patronBlockMappings = [
        'E' => 'ILSMessages::too_much_debt',
    ];

    /**
     * Mappings from renewal block reasons.
     *
     * Default is 'renew_item_no'.
     *
     * @var array
     */
    protected array $renewalBlockMappings = [
        'deniedReserved' => 'renew_item_requested',
        'deniedMaxRenewalsReached' => 'renew_item_limit',
        'deniedLoanerIsBlocked' => 'ILSMessages::renewal_block',
    ];

    /**
     * Default pick up location.
     *
     * @var string
     */
    protected string $defaultPickUpLocation;

    /**
     * Request cache entry life time in seconds.
     *
     * @var int
     */
    protected int $requestCacheTTL = 300;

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

        if ($mappings = $this->config['PatronBlockMappings'] ?? []) {
            $this->patronBlockMappings = array_merge($this->patronBlockMappings, $mappings);
        }

        $this->defaultPickUpLocation = $this->config['Holds']['defaultPickUpLocation'] ?? '';
        if ($this->defaultPickUpLocation === 'user-selected') {
            $this->defaultPickUpLocation = false;
        }

        // Init session cache for session-specific data
        $namespace = md5($this->config['Catalog']['host']);
        $factory = $this->sessionFactory;
        $this->sessionCache = $factory($namespace);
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
        return $this->getHolding($id);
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
        return array_column($this->getItemStatusesForBiblios($ids), 'holdings');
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
        $holdings = $this->getItemStatusesForBiblios([$id]);
        return $holdings[0]['holdings'];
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
        if ('getMyTransactionHistory' === $function) {
            if (empty($this->config['TransactionHistory']['enabled'])) {
                return false;
            }
            $limit = $this->config['TransactionHistory']['max_page_size'] ?? 100;
            return [
                'max_results' => $limit,
                'sort' => [
                    '-checkout_date' => 'sort_checkout_date_desc',
                    '+checkout_date' => 'sort_checkout_date_asc',
                    '-checkin_date' => 'sort_return_date_desc',
                    '+checkin_date' => 'sort_return_date_asc',
                    '-due_date' => 'sort_due_date_desc',
                    '+due_date' => 'sort_due_date_asc',
                ],
                'default_sort' => '-checkout_date',
                'purge_all' => $this->config['TransactionHistory']['purgeAll'] ?? true,
            ];
        }
        return $this->config[$function] ?? false;
    }

    /**
     * Patron Login.
     *
     * This is responsible for authenticating a patron against the catalog.
     *
     * @param string $username The patron username
     * @param string $password The patron password
     *
     * @return mixed           Associative array of patron info on successful login,
     * null on unsuccessful login.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function patronLogin($username, $password)
    {
        $requestParams = [
            'path' => [
                'external', $this->agencyId, 'patrons', 'authenticate', 'v10',
            ],
            'errors' => true,
            'json' => [
                'libraryCardNumber' => $username,
                'pincode' => $password,
            ],
        ];
        $response = $this->makeRequest($requestParams);
        if (!in_array($response['code'], [200, 401])) {
            throw new ILSException('Problem with Cicero API.');
        }
        if (200 !== $response['code'] || 'VALID' !== ($response['data']['authenticateStatus'] ?? null)) {
            return null;
        }

        $authInfo = $response['data'];
        $patronInfo = $this->getPatronInformation($authInfo['patronId'], $authInfo['patronType']);
        return $this->createPatronArray(
            id: $authInfo['patronId'],
            firstname: $patronInfo['firstname'],
            lastname: $patronInfo['lastname'],
            cat_username: $username,
            cat_password: $password,
            email: $patronInfo['email'],
            nonDefaultFields: [
                '_patron_type' => $authInfo['patronType'],
            ],
        );
    }

    /**
     * Get Patron Profile.
     *
     * This is responsible for retrieving the profile for a specific patron.
     *
     * @param array $patron The patron array
     *
     * @throws ILSException
     * @return array        Array of the patron's profile data on success.
     */
    public function getMyProfile($patron)
    {
        return $this->getPatronInformation($patron['id'], $patron['_patron_type']);
    }

    /**
     * Check whether the patron is blocked from placing requests (holds/ILL/SRR).
     *
     * @param array $patron Patron data from patronLogin().
     *
     * @return mixed A boolean false if no blocks are in place and an array
     * of block reasons if blocks are in place
     */
    public function getRequestBlocks($patron)
    {
        return $this->getPatronBlocks($patron);
    }

    /**
     * Check whether the patron has any blocks on their account.
     *
     * @param array $patron Patron data from patronLogin().
     *
     * @return mixed A boolean false if no blocks are in place and an array
     * of block reasons if blocks are in place
     */
    public function getAccountBlocks($patron)
    {
        return $this->getPatronBlocks($patron);
    }

    /**
     * Get Pick Up Locations.
     *
     * This is responsible for getting a list of valid library locations for
     * holds / recall retrieval
     *
     * @param array $patron      Patron information returned by the patronLogin
     * method.
     * @param array $holdDetails Optional array, only passed in when getting a list
     * in the context of placing or editing a hold. When placing a hold, it contains
     * most of the same values passed to placeHold, minus the patron data. When
     * editing a hold it contains all the hold information returned by getMyHolds.
     * May be used to limit the pickup options or may be ignored. The driver must
     * not add new options to the return array based on this data or other areas of
     * VuFind may behave incorrectly.
     *
     * @throws ILSException
     * @return array        An array of associative arrays with locationID and
     * locationDisplay keys
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getPickUpLocations($patron = false, $holdDetails = null)
    {
        if (!empty($this->config['pickUpLocations'])) {
            $locations = [];
            foreach ($this->config['pickUpLocations'] as $id => $location) {
                $locations[] = [
                    'locationID' => $id,
                    'locationDisplay' => $this->getTranslatedString($id, $location),
                ];
            }
            return $locations;
        }

        $requestParams = [
            'path' => [
                'external', 'v1', $this->agencyId, 'branches',
            ],
            'cache' => true,
        ];
        $response = $this->makeRequest($requestParams);

        $locations = [];
        foreach ($response['data'] as $branch) {
            $locations[] = [
                'locationID' => $branch['branchId'],
                'locationDisplay' => $this->getTranslatedString($branch['branchId'], $branch['title']),
            ];
        }

        usort($locations, [$this, 'pickupLocationSortFunction']);
        return $locations;
    }

    /**
     * Get Default Pick Up Location.
     *
     * Returns the default pick up location
     *
     * @param array $patron      Patron information returned by the patronLogin
     * method.
     * @param array $holdDetails Optional array, only passed in when getting a list
     * in the context of placing a hold; contains most of the same values passed to
     * placeHold, minus the patron data. May be used to limit the pickup options
     * or may be ignored.
     *
     * @return false|string      The default pickup location for the patron or false
     * if the user has to choose.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getDefaultPickUpLocation($patron = false, $holdDetails = null)
    {
        return $this->defaultPickUpLocation;
    }

    /**
     * Get Patron Transactions.
     *
     * This is responsible for retrieving all transactions (i.e. checked out items)
     * by a specific patron.
     *
     * @param array $patron The patron array from patronLogin
     * @param array $params Parameters
     *
     * @throws DateException
     * @throws ILSException
     * @return array        Array of the patron's transactions on success.
     */
    public function getMyTransactions($patron, $params = [])
    {
        $requestParams = [
            'path' => [
                'external', $this->agencyId, 'patrons', $patron['id'], 'loans', 'v2',
            ],
        ];
        $response = $this->makeRequest($requestParams);

        $transactions = [];
        foreach ($response['data'] as $entry) {
            $details = $entry['loanDetails'];

            $dueStatus = false;
            $now = time();
            $dueTimeStamp = strtotime($details['dueDate']);
            if (is_numeric($dueTimeStamp)) {
                if ($now > $dueTimeStamp) {
                    $dueStatus = 'overdue';
                } elseif ($now > $dueTimeStamp - (1 * 24 * 60 * 60)) {
                    $dueStatus = 'due';
                }
            }

            $renewable = $entry['isRenewable'];
            $renewals = $details['renewalCount'];
            $message = '';
            if (!$renewable) {
                $message = $this->renewalBlockMappings[reset($entry['renewalStatusList'])] ?? 'renew_item_no';
            }

            $transaction = [
                'id' => $details['recordId'],
                'checkout_id' => $details['loanId'],
                'item_id' => $details['materialItemNumber'],
                'barcode' => $details['materialItemNumber'],
                'volume' => $details['periodical']['displayText'] ?? '',
                'checkoutDate' => $this->convertDate($details['loanDate'], true),
                'duedate' => $this->convertDate($details['dueDate']),
                'dueStatus' => $dueStatus,
                'renew' => $renewals,
                'renewable' => $renewable,
                'message' => $message,
            ];

            $transactions[] = $transaction;
        }

        return $transactions;
    }

    /**
     * Get Renew Details.
     *
     * @param array $checkOutDetails An array of item data
     *
     * @return string Data for use in a form field
     */
    public function getRenewDetails($checkOutDetails)
    {
        return $checkOutDetails['checkout_id'] . '|' . $checkOutDetails['item_id'];
    }

    /**
     * Renew My Items.
     *
     * Function for attempting to renew a patron's items. The data in
     * $renewDetails['details'] is determined by getRenewDetails().
     *
     * @param array $renewDetails An array of data required for renewing items
     * including the Patron ID and an array of renewal IDS
     *
     * @return array              An array of renewal information keyed by item ID
     */
    public function renewMyItems($renewDetails)
    {
        $patron = $renewDetails['patron'];

        $loanIds = [];
        $loanIdToItemIdMap = [];
        foreach ($renewDetails['details'] as $details) {
            [$checkoutId, $itemId] = explode('|', $details);
            $loanIds[] = (int)$checkoutId;
            $loanIdToItemIdMap[(int)$checkoutId] = $itemId;
        }

        $requestParams = [
            'path' => [
                'external', $this->agencyId, 'patrons', $patron['id'], 'loans', 'renew', 'v2',
            ],
            'json' => $loanIds,
        ];
        $response = $this->makeRequest($requestParams);

        $results = ['details' => []];
        foreach ($response['data'] as $entry) {
            $details = $entry['loanDetails'];
            if (!($itemId = $loanIdToItemIdMap[$details['loanId']] ?? null)) {
                continue;
            }

            $status = reset($entry['renewalStatus']);
            if ('renewed' !== $status) {
                $msg = $this->renewalBlockMappings[$status] ?? $status;
                $results['details'][$itemId] = [
                    'item_id' => $itemId,
                    'success' => false,
                    'sysMessage' => $this->translationPrefix . $msg,
                ];
            } else {
                $results['details'][$itemId] = [
                    'item_id' => $itemId,
                    'success' => true,
                    'new_date' => $this->convertDate($details['dueDate']),
                ];
            }
        }
        return $results;
    }

    /**
     * Get Patron Transaction History.
     *
     * This is responsible for retrieving all historic transactions (i.e. checked
     * out items) by a specific patron.
     *
     * @param array $patron The patron array from patronLogin
     * @param array $params Parameters
     *
     * @throws DateException
     * @throws ILSException
     * @return array        Array of the patron's historic transactions on success.
     */
    public function getMyTransactionHistory($patron, $params)
    {
        $requestParams = [
            'path' => [
                'external', $this->agencyId, 'patrons', $patron['id'], 'loans', 'withhistoricalloans', 'v1',
            ],
        ];
        $response = $this->makeRequest($requestParams);

        $transactions = [];
        foreach ($response['data']['historicalMaterialLoans'] as $entry) {
            $transaction = [
                'id' => $entry['recordId'],
                'checkout_id' => $entry['loanId'],
                'item_id' => $entry['materialItemNumber'],
                'barcode' => $entry['materialItemNumber'],
                'volume' => $entry['periodical']['displayText'] ?? '',
                'publication_year' => '',
                'checkoutDate' => $this->convertDate($entry['loanDate'], true),
                'duedate' => $this->convertDate($entry['dueDate']),
                'returnDate' => $this->convertDate($entry['returnedDate']),
            ];

            $transactions[] = $transaction;
        }

        return [
            'count' => count($transactions),
            'transactions' => $transactions,
        ];
    }

    /**
     * Get Patron Holds.
     *
     * This is responsible for retrieving all holds by a specific patron.
     *
     * @param array $patron The patron array from patronLogin
     *
     * @throws DateException
     * @throws ILSException
     * @return array        Array of the patron's holds on success.
     */
    public function getMyHolds($patron)
    {
        return [];
    }

    /**
     * Get Patron Fines.
     *
     * This is responsible for retrieving all fines by a specific patron.
     *
     * @param array $patron The patron array from patronLogin
     *
     * @throws DateException
     * @throws ILSException
     * @return array        Array of the patron's fines on success.
     */
    public function getMyFines($patron)
    {
        return [];
    }

    /**
     * Pickup location sort function.
     *
     * @param array $a First pickup location record to compare
     * @param array $b Second pickup location record to compare
     *
     * @return int
     */
    protected function pickupLocationSortFunction($a, $b)
    {
        $result = $this->getSorter()->compare(
            $a['locationDisplay'],
            $b['locationDisplay']
        );
        if ($result == 0) {
            $result = $a['locationID'] - $b['locationID'];
        }
        return $result;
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
     * Get Item Statuses.
     *
     * This is responsible for retrieving the status information of a certain
     * record.
     *
     * @param array $ids     The record ids to retrieve the holdings for
     * @param array $patron  Patron information, if available
     * @param array $options Extra options
     *
     * @return array On success an array of arrays with the key "total" containing the
     * total number of items for the given bib id, and the key "holdings" containing
     * an array of holding information.
     */
    protected function getItemStatusesForBiblios($ids, $patron = null, array $options = [])
    {
        $results = [];

        $requestParams = [
            'path' => [
                'external', $this->agencyId, 'catalog', 'holdings', 'v6',
            ],
            'errors' => true,
            'query' => [
                'recordid' => $ids,
            ],
        ];
        $response = $this->makeRequest($requestParams);
        if (404 === $response['code']) {
            return $results;
        }
        if (200 !== $response['code']) {
            throw new ILSException('Problem with Cicero API.');
        }

        foreach ($response['data'] as $record) {
            // Prepare result array with default values. If no API result can be received these will be returned.
            $recordResults = ['total' => 0, 'holdings' => []];

            $holdable = $record['reservable'] ?? false;
            foreach ($record['holdings'] ?? [] as $holding) {
                $location = $this->formatLocation($holding);
                $number = $this->formatCallNumber($holding);

                foreach ($holding['materials'] ?? [] as $item) {
                    $returnDate = $item['returnDate'] ?? null;
                    $duedate = $returnDate ? $this->convertDate($returnDate) : null;
                    $ciceroStatus = $item['materialStateHolding'] ?? '';
                    $status = $this->itemStatusMappings[$ciceroStatus] ?? $ciceroStatus;
                    $entry = [
                        'id' => $record['recordId'],
                        'item_id' => $item['itemNumber'] ?? '',
                        'location' => $location,
                        'availability' => new AvailabilityStatus($item['available'] ?? false, $status),
                        'status_array' => [$status],
                        'reserve' => 'N',
                        'callnumber' => $number,
                        'duedate' => $duedate,
                        'number' => $item['periodical']['displayText'] ?? '',
                        'is_holdable' => $holdable,
                    ];
                    $recordResults['holdings'][] = $entry;
                    ++$recordResults['total'];
                }
            }
            $results[] = $recordResults;
        }

        return $results;
    }

    /**
     * Get patron information.
     *
     * @param string $patronId   Patron ID
     * @param string $patronType Patron type
     *
     * @return array
     */
    protected function getPatronInformation(string $patronId, string $patronType): array
    {
        $requestParams = [
            'path' => [
                'external', $this->agencyId, 'patrons', strtolower($patronType), $patronId, 'v4',
            ],
        ];
        $response = $this->makeRequest($requestParams);

        $patronInfo = $response['data'];

        $email = null;
        // Pick first email address set to receive notifications:
        foreach ($patronInfo['emailAddresses'] ?? [] as $emailAddress) {
            if ($emailAddress['receiveNotification']) {
                $email = $emailAddress['emailAddress'];
                break;
            }
        }
        // Use any first email address as fallback:
        $email ??= $patronInfo['emailAddresses'][0]['emailAddress'] ?? null;

        // Cache block status:
        $cacheId = "blocks|$patronId";
        $this->putCachedData($cacheId, $patronInfo['blockStatus'] ?? []);

        // Not all patron types have all the same fields, so we need to use null coalescing widely.
        // At least name is available for all types.
        [$lastName, $firstName] = 'PERSON' === $patronType
            ? $this->getLastAndFirstName($patronInfo['name'] ?? '')
            : [$patronInfo['name'] ?? '', ''];
        $messages = ($note = $patronInfo['patronNote'] ?? null) ? [['message' => $note]] : [];
        return $this->createProfileArray(
            firstname: $firstName,
            lastname: $lastName,
            phone: $patronInfo['phoneNumbers'][0]['phoneNumber'] ?? null,
            address1: $patronInfo['address']['street'] ?? null,
            address2: $patronInfo['address']['coName'] ?? null,
            zip: $patronInfo['address']['postalCode'] ?? null,
            city: $patronInfo['address']['city'] ?? null,
            birthdate: $patronInfo['birthday'] ?? '',
            home_library: $patronInfo['preferredPickupBranch']['branchId'] ?? null,
            nonDefaultFields: [
                'email' => $email,
                'messages' => $messages,
                '_block_status' => $patronInfo['blockStatus'] ?? null,
            ]
        );
    }

    /**
     * Get patron's blocks, if any.
     *
     * @param array $patron Patron
     *
     * @return false|array A boolean false if no blocks are in place and an array of block reasons if blocks are in
     * place
     */
    protected function getPatronBlocks(array $patron): false|array
    {
        $patronId = $patron['id'];
        $cacheId = "blocks|$patronId";
        $blockReason = $this->getCachedData($cacheId);
        if (null === $blockReason) {
            $patronInformation = $this->getPatronInformation($patron['id'], $patron['_patron_type']);
            $blockReason = $patronInformation['_block_status'];
        }
        if (!$blockReason) {
            return false;
        }
        if (!($reason = $blockReason['message'] ?? null)) {
            $reason = $this->patronBlockMappings[$blockReason['blockedReason'] ?? '-']
                ?? 'ILSMessages::checkout_block';
        }

        return [$reason];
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
     * cache    If true, the response is cached based on the URL and any cached
     *          one can be returned on subsequent calls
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

        // Add params:
        if ($queryParams = $request['query'] ?? null) {
            $join = (str_contains($apiUrl, '?') ? '&' : '?');
            // Manually build the query because array parameters need to be repeated:
            foreach ($queryParams as $key => $values) {
                foreach ((array)$values as $value) {
                    $apiUrl .= $join . urlencode($key) . '=' . urlencode($value);
                    $join = '&';
                }
            }
        }

        $cacheKey = ($request['cache'] ?? false) ? 'Request|' . md5($apiUrl) : null;
        if ($cacheKey && $cachedResult = $this->getCachedData($cacheKey)) {
            return $cachedResult;
        }

        $headers = [
            'Content-Type' => 'application/json',
            'X-Session' => $this->getSessionKey(),
            ...($request['headers'] ?? []),
        ];

        $timeout = $this->config['Catalog']['http_timeout'] ?? 30;

        // Send request and retrieve response:
        $startTime = microtime(true);
        $client = $this->guzzleService->createGuzzleClient($apiUrl, $timeout);
        $body = isset($request['json']) ? json_encode($request['json']) : '';
        $method = $request['method'] ?? ($body ? 'POST' : 'GET');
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

        $result = [
            'data' => $decodedResult,
            'code' => (int)$response->getStatusCode(),
            'headers' => $response->getHeaders(),
        ];
        if ($cacheKey) {
            $this->putCachedData($cacheKey, $result, $this->requestCacheTTL);
        }
        return $result;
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
     * Format a call number string.
     *
     * @param array $holding Holdings record
     *
     * @return string
     */
    protected function formatCallNumber(array $holding): string
    {
        return $this->formatPlaceholderString(
            $holding,
            $this->config['Holdings']['callNumberFormat'] ?? []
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

    /**
     * Convert a date to display format.
     *
     * @param ?string $date     Date
     * @param bool    $withTime Whether the date includes time
     *
     * @return string
     */
    protected function convertDate(?string $date, bool $withTime = false): string
    {
        if (!$date) {
            return '';
        }
        $createFormat = $withTime ? 'Y-m-d\TH:i:s' : 'Y-m-d';
        if (str_contains($date, '+')) {
            $createFormat .= 'P';
        }
        // Drop fractions of second:
        if ($withTime) {
            $date = preg_replace('/\.\d+$/', '', $date);
        }
        return $this->dateConverter->convertToDisplayDate($createFormat, $date);
    }
}
