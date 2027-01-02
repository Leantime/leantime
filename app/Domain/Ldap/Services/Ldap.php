<?php

namespace Leantime\Domain\Ldap\Services;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use LDAP\Connection;
use Leantime\Core\Configuration\Environment;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Users\Events\UserCreated;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

class Ldap
{
    private false|Connection $ldapConnection;

    private mixed $host;

    private mixed $port;

    private mixed $ldapDomain;

    private mixed $ldapUri;

    private mixed $ldapDn; // DN where users are located (including baseDn)

    private mixed $ldapKeys = [
        'username' => 'uid',
        'groups' => 'memberof',
        'email' => 'mail',
        'firstname' => 'displayname',
        'lastname' => '',
        'phone' => 'telephonenumber',
        'jobTitle' => 'title',
        'jobLevel' => 'level',
        'department' => 'department',
    ];

    /**
     * Attribute mapping used when LEAN_LDAP_KEYS is unset or invalid, and to fill keys a
     * configured mapping leaves out.
     */
    private const DEFAULT_LDAP_KEYS = [
        'username' => 'uid',
        'groups' => 'memberof',
        'email' => 'mail',
        'firstname' => 'displayname',
        'lastname' => '',
        'phone' => 'telephonenumber',
        'jobTitle' => 'title',
        'jobLevel' => 'level',
        'department' => 'department',
    ];

    private mixed $ldapLtGroupAssignments = [];

    private mixed $settingsRepo;

    private int $defaultRoleKey;

    private mixed $directoryType = 'OL';

    private Environment $config;

    /** @var array<string, string> Directory username by the email address a person signed in with. */
    private array $usernamesByEmail = [];

    public mixed $useLdap;

    public mixed $autoCreateUser;

    /**
     * @throws BindingResolutionException
     */
    public function __construct(bool|Environment $differentConfig = false)
    {

        $this->settingsRepo = app()->make(SettingRepository::class);

        if (! $differentConfig) {
            $this->config = app()->make(Environment::class);
            // Map config vars
            $this->useLdap = $this->config->useLdap;

            // Don't do anything else if ldap is turned off
            if ($this->useLdap === false) {
                return;
            }

            // Prepare and map in case we want to get the config from somewhere else in the future
            $this->host = $this->config->ldapHost;
            $this->ldapDn = $this->config->ldapDn;
            $this->defaultRoleKey = (int) $this->config->ldapDefaultRoleKey;
            $this->port = $this->config->ldapPort;
            $this->ldapLtGroupAssignments = json_decode(stripslashes(trim($this->config->ldapLtGroupAssignments)));
            $this->ldapKeys = $this->settingsRepo->getSetting('companysettings.ldap.ldapKeys') ? json_decode($this->settingsRepo->getSetting('companysettings.ldap.ldapKeys')) : json_decode(stripslashes(trim($this->config->ldapKeys)));
            $this->directoryType = $this->config->ldapType;

            $this->ldapDomain = $this->config->ldapDomain;
            $this->ldapUri = $this->config->ldapUri;

            if (! is_object($this->ldapLtGroupAssignments) || json_last_error() !== JSON_ERROR_NONE) {
                Log::error('LDAP: Group Assignment array failed to parse. Please check for valid json. Error: '.json_last_error_msg());
                $this->ldapLtGroupAssignments = [];
            }

            if (! is_object($this->ldapKeys) || json_last_error() !== JSON_ERROR_NONE) {
                Log::error('LDAP: Ldap Keys failed to parse. Please check for valid json. Error: '.json_last_error_msg());
                $this->ldapKeys = (object) self::DEFAULT_LDAP_KEYS;
            } else {
                // A mapping that leaves keys out (e.g. only username/email/groups) used to hit
                // "Undefined property" on every login, which Laravel turns into a 500.
                $this->ldapKeys = self::withDefaultKeys($this->ldapKeys);
            }
        }

    }

    public function connect(): bool
    {

        if (! $this->config->useLdap) {
            return false;
        }

        if (function_exists('ldap_connect')) {
            if ($this->ldapUri !== '' && str_starts_with($this->ldapUri, 'ldap')) {
                $this->ldapConnection = ldap_connect($this->ldapUri);
            } else {
                $this->ldapConnection = ldap_connect($this->host, $this->port);
            }

            ldap_set_option($this->ldapConnection, LDAP_OPT_PROTOCOL_VERSION, 3) or exit('Unable to set LDAP protocol version');
            ldap_set_option($this->ldapConnection, LDAP_OPT_REFERRALS, 0); // We need this for doing an LDAP search.

            if ($this->config->debug) {
                ldap_set_option($this->ldapConnection, LDAP_OPT_DEBUG_LEVEL, 7);
            }

            return true;
        }

        Log::error('ldap extension not installed');

        return false;
    }

    public function bind(string $username = '', string $password = ''): bool
    {

        if ($username !== '' && $password !== '') {
            $passwordBind = $password;

            // AD allows usenrame login
            if ($this->directoryType === 'AD') {
                $usernameDN = $username;

                // Suppress the PHP warning ldap_bind() emits on invalid
                // credentials. Without @, Laravel's error handler promotes it to
                // an ErrorException and a 500, instead of the normal
                // wrong-username/password message. We act on the bool return. (#3374)
                if (str_contains($usernameDN, '@')) {
                    $bind = @ldap_bind($this->ldapConnection, $usernameDN, $passwordBind);
                } else {
                    $bind = @ldap_bind($this->ldapConnection, $usernameDN.'@'.$this->ldapDomain, $passwordBind);
                }

                if ($bind) {
                    return true;
                }
            } else {
                // ldap_errno() is negative when the directory didn't answer at all. Asking it again
                // would only make people with a local account wait longer.
                $bind = $this->bindAsUsername($username, $passwordBind)
                    || (str_contains($username, '@')
                        && ldap_errno($this->ldapConnection) > 0
                        && $this->bindAsEmail($username, $passwordBind));
            }
            if ($bind) {
                return true;
            }

            if ((bool) $this->config->debug) {
                Log::error(ldap_error($this->ldapConnection));
                ldap_get_option($this->ldapConnection, LDAP_OPT_DIAGNOSTIC_MESSAGE, $err);
                if ($err) {
                    Log::error($err);
                }
            }
        }

        return false;
    }

    /**
     * OL requires distinguished name login, built from the username attribute.
     */
    private function bindAsUsername(string $username, string $password): bool
    {
        return @ldap_bind($this->ldapConnection, $this->dnFromUsername($username), $password);
    }

    private function dnFromUsername(string $username): string
    {
        return $this->ldapKeys->username.'='.ldap_escape($username, '', LDAP_ESCAPE_DN).','.$this->ldapDn;
    }

    /**
     * Signs in the person whose directory entry has this email address, with the DN of that entry.
     * It doesn't have to be <username attribute>=...,<LEAN_LDAP_DN>.
     *
     * Directories that refuse anonymous searches can't tell us the username, so there the part
     * before the @ is tried. Either way the entry must carry the email address that was typed:
     * bob@example.com can belong to "robert" while "bob" is somebody else.
     */
    private function bindAsEmail(string $email, string $password): bool
    {
        $entry = $this->findEntryByEmail($email);

        if ($entry === null || ! @ldap_bind($this->ldapConnection, $entry['dn'], $password)) {
            return false;
        }

        $username = $entry['username'];

        if (! in_array(strtolower($email), array_map(strtolower(...), $this->emailAddresses($username)), true)) {
            return false;
        }

        $this->usernamesByEmail[$email] = $username;

        return true;
    }

    /**
     * @return array{dn: string, username: string}|null Null when no entry, or more than one, has this email address.
     */
    private function findEntryByEmail(string $email): ?array
    {
        $filter = '('.$this->ldapKeys->email.'='.ldap_escape($email, '', LDAP_ESCAPE_FILTER).')';

        // The failed bind before this left the connection anonymous.
        $result = @ldap_search($this->ldapConnection, $this->ldapDn, $filter, [$this->ldapKeys->username]);

        if ($result === false) {
            $username = $this->extractLdapFromUsername($email);

            return $username === '' ? null : ['dn' => $this->dnFromUsername($username), 'username' => $username];
        }

        $entries = ldap_get_entries($this->ldapConnection, $result);

        if ($entries === false || $entries['count'] !== 1) {
            return null;
        }

        $username = $this->firstAttributeValue($entries[0], $this->ldapKeys->username);

        return $username === '' ? null : ['dn' => $entries[0]['dn'], 'username' => $username];
    }

    /**
     * The username to look a person up by, from what they typed to sign in.
     */
    private function directoryUsername(string $login): string
    {
        return $this->usernamesByEmail[$login] ?? $this->extractLdapFromUsername($login);
    }

    public function getEmail(string $username): string
    {
        return $this->emailAddresses($username)[0] ?? '';
    }

    /**
     * @return array<int, string> All email addresses of the entry. Leantime uses the first one for the account.
     */
    private function emailAddresses(string $username): array
    {
        if (! $this->ldapConnection) {
            Log::error('LDAP: No connection established');

            return [];
        }
        $filter = '('.$this->ldapKeys->username.'='.ldap_escape($this->directoryUsername($username), '', LDAP_ESCAPE_FILTER).')';

        $attr = [$this->ldapKeys->groups, $this->ldapKeys->firstname, $this->ldapKeys->lastname, $this->ldapKeys->email];

        $result = ldap_search($this->ldapConnection, $this->ldapDn, $filter, $attr) or exit('Unable to search LDAP server');
        $entries = ldap_get_entries($this->ldapConnection, $result);

        if ($entries === false && (bool) $this->config->debug) {
            Log::error(ldap_error($this->ldapConnection));
            ldap_get_option($this->ldapConnection, LDAP_OPT_DIAGNOSTIC_MESSAGE, $err);
            if ($err) {
                Log::error($err);
            }
        }

        $addresses = $entries[0][strtolower($this->ldapKeys->email)] ?? [];

        return is_array($addresses) ? array_map(strval(...), array_values(array_diff_key($addresses, ['count' => true]))) : [];
    }

    public function getSingleUser(string $username): array|false
    {

        if (! $this->ldapConnection) {
            Log::error('LDAP: No connection established');

            return false;
        }

        $filter = '('.$this->ldapKeys->username.'='.ldap_escape($this->directoryUsername($username), '', LDAP_ESCAPE_FILTER).')';

        $attr = [$this->ldapKeys->groups, $this->ldapKeys->firstname, $this->ldapKeys->lastname, $this->ldapKeys->email, $this->ldapKeys->phone, $this->ldapKeys->jobTitle, $this->ldapKeys->jobLevel, $this->ldapKeys->department];

        $result = ldap_search($this->ldapConnection, $this->ldapDn, $filter, $attr) or exit('Unable to search LDAP server');
        $entries = ldap_get_entries($this->ldapConnection, $result);

        if ($entries === false || ! isset($entries[0])) {
            if ((bool) $this->config->debug) {
                Log::error(ldap_error($this->ldapConnection));
                ldap_get_option($this->ldapConnection, LDAP_OPT_DIAGNOSTIC_MESSAGE, $err);
                if ($err) {
                    Log::error($err);
                }
            }

            return false;
        }

        // Find Role
        $role = $this->roleFromGroups($entries[0]);

        /*
         *  The ldap_get_entries function returns all LDAP atribute names in lowercase to insure consistency.
         *  A few of these were not camelCase and were already lowercase so they showed up ie; lastname
         *  But givenName did not as it needed to be normalized to match the PHP LDAP return
         *  Example before and after code change - which has been applied to all LDAP vars in the same fashion
            $firstname = isset($entries[0][$this->ldapKeys->firstname])             ? $entries[0][           $this->ldapKeys->firstname ][0] : '';
            $firstname = isset($entries[0][strtolower($this->ldapKeys->firstname)]) ? $entries[0][strtolower($this->ldapKeys->firstname)][0] : '';
        */

        // Find Firstname & Lastname
        $firstname = isset($entries[0][strtolower($this->ldapKeys->firstname)]) ? $entries[0][strtolower($this->ldapKeys->firstname)][0] : '';
        $lastname = isset($entries[0][strtolower($this->ldapKeys->lastname)]) ? $entries[0][strtolower($this->ldapKeys->lastname)][0] : '';
        $phone = isset($entries[0][strtolower($this->ldapKeys->phone)]) ? $entries[0][strtolower($this->ldapKeys->phone)][0] : '';
        $uname = isset($entries[0][strtolower($this->ldapKeys->email)]) ? $entries[0][strtolower($this->ldapKeys->email)][0] : '';
        $jobTitle = isset($entries[0][strtolower($this->ldapKeys->jobTitle)]) ? $entries[0][strtolower($this->ldapKeys->jobTitle)][0] : '';
        $jobLevel = isset($entries[0][strtolower($this->ldapKeys->jobLevel)]) ? $entries[0][strtolower($this->ldapKeys->jobLevel)][0] : '';
        $department = isset($entries[0][strtolower($this->ldapKeys->department)]) ? $entries[0][strtolower($this->ldapKeys->department)][0] : '';

        if ($this->config->debug) {
            Log::debug("LEANTIME: Testing the logging\n");

            Log::debug("LEANTIME: >>>Attributes Begin>>>>>>\n");
            Log::debug("LEANTIME: fn $firstname");
            Log::debug("LEANTIME: sn $lastname");
            Log::debug("LEANTIME: phone $phone");
            Log::debug("LEANTIME: role $role");
            Log::debug("LEANTIME: username $uname ");
            Log::debug("LEANTIME: jobTitle $jobTitle ");
            Log::debug("LEANTIME: jobLevel $jobLevel ");
            Log::debug("LEANTIME: department $department ");
            Log::debug("LEANTIME: >>>Attributes End>>>>>>\n");
        }

        return [
            'user' => $uname,
            'firstname' => $firstname,
            'lastname' => $lastname,
            'role' => $role,
            'phone' => $phone,
            'jobTitle' => $jobTitle,
            'jobLevel' => $jobLevel,
            'department' => $department,
        ];
    }

    public function extractLdapFromUsername(string $username): string
    {

        $getLdap = explode('@', $username);

        return $getLdap[0];
    }

    public function getAllMembers(): array|false
    {

        if (function_exists('ldap_search')) {
            $attr = [$this->ldapKeys->groups, $this->ldapKeys->firstname, $this->ldapKeys->lastname];

            $filter = '(cn=*)';

            $result = ldap_search($this->ldapConnection, $this->ldapDn, $filter, $attr) or exit('Unable to search LDAP server');
            $entries = ldap_get_entries($this->ldapConnection, $result);

            $allUsers = [];

            foreach ($entries as $key => $row) {
                if (isset($row['dn'])) {
                    preg_match('/(?:^|.*,)uid=(.*?)(?:,.*$|$)/', $row['dn'], $usernameArray);

                    if (count($usernameArray) > 0) {
                        $allUsers[] = $this->getSingleUser($usernameArray[1]);
                    }
                }
            }

            return $allUsers;
        }

        Log::error('ldap extension not installed');

        return false;
    }

    /**
     * Updates the people who have an account and adds one for the others.
     *
     * @param  array<int, array<string, mixed>>  $ldapUsers  Rows from getSingleUser().
     * @return list<string> The email addresses no account could be added for.
     *
     * @throws BindingResolutionException
     */
    public function upsertUsers(array $ldapUsers): array
    {
        $notAdded = [];
        $userRepo = app()->make(UserRepository::class);

        foreach ($ldapUsers as $user) {
            // Update. Look the user up whatever their status: a deactivated account is updated
            // (and stays deactivated) instead of being inserted again, which hits the unique username.
            $checkUser = $userRepo->getUserByEmail($user['user'], '');

            if (is_array($checkUser)) {
                $userRepo->patchUser($checkUser['id'], ['firstname' => $user['firstname'], 'lastname' => $user['lastname'], 'role' => $user['role']]);
            } else {
                // Insert
                $userArray = [
                    'firstname' => $user['firstname'],
                    'lastname' => $user['lastname'],
                    'phone' => $user['phone'],
                    'user' => $user['user'],
                    'role' => $user['role'],
                    'password' => '',
                    'clientId' => '',
                    'jobTitle' => $user['jobTitle'],
                    'jobLevel' => $user['jobLevel'],
                    'department' => $user['department'],
                    'source' => 'ldap',
                ];

                $newUserId = $userRepo->addUser($userArray);
                if ($newUserId !== false) {
                    UserCreated::dispatch(userId: (int) $newUserId, role: (int) $userArray['role'], source: 'ldap');
                } else {
                    $notAdded[] = (string) $user['user'];
                }
            }
        }

        return $notAdded;
    }

    /**
     * First value of an attribute on an ldap_get_entries() entry.
     *
     * ldap_get_entries() returns attribute names in lowercase, but admins configure them as
     * the directory spells them (userPrincipalName, memberOf). Looking them up as configured
     * missed every camelCase attribute: the email came back empty and login failed.
     *
     * @param  array  $entry  One entry from ldap_get_entries().
     * @param  string  $attribute  Attribute name as configured in LEAN_LDAP_KEYS.
     * @return string The first value, or '' when the attribute is absent.
     */
    private function firstAttributeValue(array $entry, string $attribute): string
    {
        $values = $entry[strtolower($attribute)] ?? null;

        return is_array($values) && isset($values[0]) ? (string) $values[0] : '';
    }

    /**
     * Highest Leantime role granted by the user's LDAP groups, never below the default role.
     *
     * Group attribute names are lowercased like every other attribute (memberOf never matched
     * before), and DNs are compared case-insensitively, as LDAP itself does.
     *
     * @param  array  $entry  One entry from ldap_get_entries().
     * @return int Role key.
     */
    private function roleFromGroups(array $entry): int
    {
        $role = $this->defaultRoleKey;
        $groups = $entry[strtolower($this->ldapKeys->groups)] ?? null;

        if (! is_array($groups)) {
            return $role;
        }

        foreach ($groups as $index => $groupDn) {
            // ldap_get_entries() adds a "count" key next to the values.
            if ($index === 'count' || ! is_string($groupDn)) {
                continue;
            }

            foreach ($this->ldapLtGroupAssignments as $key => $row) {
                if ($row->ldapRole !== '' && (int) $key > $role && stripos($groupDn, $row->ldapRole) !== false) {
                    $role = (int) $key;
                }
            }
        }

        return $role;
    }

    /**
     * Fill the keys a configured attribute mapping leaves out with the defaults.
     *
     * @param  object  $configured  Decoded LEAN_LDAP_KEYS (or the companysettings override).
     * @return object Mapping with every key the service reads.
     */
    private static function withDefaultKeys(object $configured): object
    {
        return (object) array_merge(self::DEFAULT_LDAP_KEYS, array_filter((array) $configured, is_string(...)));
    }
}
