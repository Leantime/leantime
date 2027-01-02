<?php

namespace Leantime\Domain\Ldap\Services {

    use Unit\app\Domain\Ldap\Services\LdapEmailLoginTest;

    // The service calls these unqualified, so PHP finds the ones in its namespace first.
    // They answer from the directory in LdapEmailLoginTest instead of a server.
    function ldap_bind($connection, string $dn, string $password): bool
    {
        return LdapEmailLoginTest::bind($dn, $password);
    }

    function ldap_errno($connection): int
    {
        return LdapEmailLoginTest::errno();
    }

    function ldap_search($connection, string $base, string $filter, array $attributes): array|false
    {
        return LdapEmailLoginTest::search($filter);
    }

    function ldap_get_entries($connection, array $result): array
    {
        return ['count' => count($result)] + $result;
    }
}

namespace Unit\app\Domain\Ldap\Services {

    use Leantime\Core\Configuration\Environment;
    use Leantime\Domain\Ldap\Services\Ldap;
    use PHPUnit\Framework\TestCase;

    /**
     * With LDAP on, the login field asks for "username or email". On OpenLDAP the email address
     * was used as the username, so signing in with it always failed.
     */
    final class LdapEmailLoginTest extends TestCase
    {
        private const PEOPLE = [
            'ada' => 'ada@example.com',
            'robert' => 'bob@example.com',
            'bob' => 'bobby@example.com',
            'twin1' => 'shared@example.com',
            'twin2' => 'shared@example.com',
            'grace' => 'grace@example.com',
            'alan' => ['alan@example.com', 'turing@example.com'],
        ];

        // Everybody else is directly below the configured DN.
        private const OTHER_DNS = ['grace' => 'cn=Grace,ou=sales,ou=people,dc=example,dc=com'];

        private static bool $anonymousSearch = true;

        private static bool $signedIn = false;

        private static bool $reachable = true;

        private static int $requests = 0;

        protected function setUp(): void
        {
            if (! extension_loaded('ldap')) {
                $this->markTestSkipped('The LDAP login path needs the ldap extension.');
            }

            self::$anonymousSearch = true;
            self::$signedIn = false;
            self::$reachable = true;
            self::$requests = 0;
        }

        /** -1: can't contact the server. 49: invalid credentials. */
        public static function errno(): int
        {
            return self::$reachable ? 49 : -1;
        }

        public static function bind(string $dn, string $password): bool
        {
            self::$requests++;
            self::$signedIn = false;

            if (! self::$reachable) {
                return false;
            }

            foreach (array_keys(self::PEOPLE) as $uid) {
                if ($dn === self::dn($uid) && $password === "$uid-password") {
                    self::$signedIn = true;
                }
            }

            return self::$signedIn;
        }

        private static function dn(string $uid): string
        {
            return self::OTHER_DNS[$uid] ?? "uid=$uid,ou=people,dc=example,dc=com";
        }

        public static function search(string $filter): array|false
        {
            self::$requests++;

            if (! self::$reachable || (! self::$signedIn && ! self::$anonymousSearch)) {
                return false;
            }

            // Directories ignore case in these attributes.
            $filter = strtolower($filter);
            $entries = [];
            foreach (self::PEOPLE as $uid => $mail) {
                $mails = (array) $mail;

                if ($filter === "(uid=$uid)" || in_array($filter, array_map(fn ($address) => "(mail=$address)", $mails), true)) {
                    $entries[] = ['dn' => self::dn($uid), 'uid' => ['count' => 1, $uid], 'mail' => ['count' => count($mails)] + $mails];
                }
            }

            return $entries;
        }

        private function ldap(): Ldap
        {
            $ldap = (new \ReflectionClass(Ldap::class))->newInstanceWithoutConstructor();

            $config = $this->createStub(Environment::class);
            $config->debug = false;

            $properties = [
                'config' => $config,
                'ldapConnection' => ldap_connect('ldap://127.0.0.1'),
                'ldapDn' => 'ou=people,dc=example,dc=com',
                'directoryType' => 'OL',
                'defaultRoleKey' => 20,
                'ldapKeys' => (object) [
                    'username' => 'uid', 'groups' => 'memberof', 'email' => 'mail', 'firstname' => 'displayname',
                    'lastname' => 'sn', 'phone' => 'telephonenumber', 'jobTitle' => 'title', 'jobLevel' => 'level',
                    'department' => 'department',
                ],
            ];

            foreach ($properties as $name => $value) {
                (new \ReflectionProperty($ldap, $name))->setValue($ldap, $value);
            }

            return $ldap;
        }

        public static function directories(): array
        {
            return ['anonymous search allowed' => [true], 'anonymous search refused' => [false]];
        }

        /**
         * @dataProvider directories
         */
        public function test_the_username_and_the_email_address_both_sign_in(bool $anonymousSearch): void
        {
            self::$anonymousSearch = $anonymousSearch;

            foreach (['ada', 'ada@example.com'] as $login) {
                $ldap = $this->ldap();

                $this->assertTrue($ldap->bind($login, 'ada-password'), $login);
                $this->assertSame('ada@example.com', $ldap->getEmail($login));
                $this->assertSame('ada@example.com', $ldap->getSingleUser($login)['user']);
            }
        }

        public function test_an_email_address_that_differs_from_the_username_loads_its_own_entry(): void
        {
            $ldap = $this->ldap();

            $this->assertTrue($ldap->bind('bob@example.com', 'robert-password'));
            $this->assertSame('bob@example.com', $ldap->getEmail('bob@example.com'));
            $this->assertSame('bob@example.com', $ldap->getSingleUser('bob@example.com')['user']);
        }

        public function test_the_email_address_signs_in_an_entry_that_is_not_directly_below_the_configured_dn(): void
        {
            $ldap = $this->ldap();

            $this->assertTrue($ldap->bind('grace@example.com', 'grace-password'));
            $this->assertSame('grace@example.com', $ldap->getSingleUser('grace@example.com')['user']);
        }

        public function test_every_email_address_of_an_entry_signs_in_to_the_same_account(): void
        {
            foreach (['alan@example.com', 'turing@example.com', 'Turing@Example.com'] as $login) {
                $ldap = $this->ldap();

                $this->assertTrue($ldap->bind($login, 'alan-password'), $login);
                $this->assertSame('alan@example.com', $ldap->getEmail($login));
                $this->assertSame('alan@example.com', $ldap->getSingleUser($login)['user']);
            }
        }

        public function test_a_directory_that_does_not_answer_is_asked_only_once(): void
        {
            self::$reachable = false;

            $this->assertFalse($this->ldap()->bind('ada@example.com', 'ada-password'));
            $this->assertSame(1, self::$requests);
        }

        /**
         * @dataProvider directories
         */
        public function test_an_email_address_does_not_sign_in_somebody_else(bool $anonymousSearch): void
        {
            self::$anonymousSearch = $anonymousSearch;

            $this->assertFalse($this->ldap()->bind('bob@example.com', 'bob-password'));
            $this->assertFalse($this->ldap()->bind('ada@other.example', 'ada-password'));
        }

        public function test_an_email_address_two_people_share_is_refused(): void
        {
            $this->assertFalse($this->ldap()->bind('shared@example.com', 'twin1-password'));
        }

        public function test_a_wrong_password_is_refused(): void
        {
            $this->assertFalse($this->ldap()->bind('ada@example.com', 'wrong'));
        }
    }
}
