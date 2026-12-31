<?php

declare(strict_types=1);

namespace Tests\Controllers;

/**
 * Sign-in and employees for controller tests. Rows are written directly: the
 * Employee model refuses to save accounts in the testing environment.
 */
trait SignsInTrait
{
    /** Everything a test writes is rolled back, so tests cannot trip over each other. */
    protected function beginIsolation(): void
    {
        db_connect()->transBegin();
    }

    protected function endIsolation(): void
    {
        while (db_connect()->transDepth > 0) {
            db_connect()->transRollback();
        }
        db_connect()->resetTransStatus();
    }

    protected function signIn(int $personId, string $menuGroup = 'office'): void
    {
        $this->withSession(['person_id' => $personId, 'menu_group' => $menuGroup]);
    }

    /**
     * @param list<string> $grants
     */
    protected function insertEmployee(array $overrides = [], array $grants = ['home', 'customers', 'sales']): int
    {
        $db = db_connect();
        $db->table('people')->insert([
            'first_name' => $overrides['first_name'] ?? 'NonAdmin', 'last_name' => $overrides['last_name'] ?? 'User',
            'email' => $overrides['email'] ?? 'nonadmin@test.com', 'phone_number' => '555-1234',
            'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $personId = (int) $db->insertID();
        $db->table('employees')->insert([
            'person_id' => $personId, 'username' => $overrides['username'] ?? 'nonadmin',
            'password' => password_hash($overrides['password'] ?? 'password123', PASSWORD_DEFAULT), 'hash_version' => 2,
            'language_code' => 'en', 'language' => 'english',
        ]);

        foreach ($grants as $grant) {
            $db->table('grants')->insert(['permission_id' => $grant, 'person_id' => $personId, 'menu_group' => 'home']);
        }

        return $personId;
    }
}
