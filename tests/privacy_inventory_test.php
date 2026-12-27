<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Privacy inventory regression tests.
 *
 * @package mod_mmogame
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_mmogame;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Check the reviewed privacy schema inventory against the code and installed database.
 *
 * @coversNothing
 */
final class privacy_inventory_test extends \advanced_testcase {
    /**
     * Read the reviewed per-component inventory and verify the actual XMLDB table and field declarations.
     *
     * @return array Inventory.
     */
    private function inventory(): array {
        $root = dirname(__DIR__);
        $sources = ['' => $root];
        foreach (\core_component::get_plugin_list('mmogametype') as $type => $path) {
            if (is_file($path . '/db/install.xml')) {
                $sources['type/' . $type . '/'] = $path;
            }
        }
        $inventory = ['schema_sha256' => [], 'tables' => []];
        foreach ($sources as $prefix => $path) {
            $file = $path . '/docs/privacy_inventory.json';
            $this->assertFileExists($file, 'Missing type-specific privacy inventory');
            $local = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(['db/install.xml'], array_keys($local['schema_sha256']));
            $inventory['schema_sha256'][$prefix . 'db/install.xml'] = $local['schema_sha256']['db/install.xml'];
            $xml = simplexml_load_file($path . '/db/install.xml');
            $this->assertNotFalse($xml);
            $actual = [];
            foreach ($xml->TABLES->TABLE as $table) {
                $name = (string)$table['NAME'];
                $actual[$name] = [];
                foreach ($table->FIELDS->FIELD as $field) {
                    $actual[$name][] = (string)$field['NAME'];
                }
            }
            $this->assertEqualsCanonicalizing(array_keys($actual), array_keys($local['tables']));
            foreach ($local['tables'] as $name => $table) {
                $this->assertArrayNotHasKey($name, $inventory['tables'], 'Duplicate inventory ownership');
                $this->assertEqualsCanonicalizing($actual[$name], $table['fields']);
                $this->assertSame('db/install.xml', $table['source']);
                $table['source'] = $prefix . $table['source'];
                $inventory['tables'][$name] = $table;
            }
        }
        return $inventory;
    }

    /**
     * Detect schema changes that require privacy inventory review.
     */
    public function test_inventory_baseline(): void {
        $root = dirname(__DIR__);
        $inventory = $this->inventory();
        foreach ($inventory['schema_sha256'] as $file => $hash) {
            $this->assertTrue(
                is_file($root . '/' . $file) && hash('sha256', str_replace(
                    "\r\n",
                    "\n",
                    file_get_contents($root . '/' . $file)
                )) === $hash,
                'Schema differs from inventory baseline: ' . $file
            );
        }
        $tables = $inventory['tables'];
        $this->assertNotEmpty($tables, 'No inventoried tables');
        foreach ($tables as $name => $table) {
            $this->assertTrue(preg_match('/\Ammogame(?:_[a-z0-9_]+)?\z/D', $name) === 1, 'Invalid table name');
            $this->assertTrue(
                in_array($table['source'], array_keys($inventory['schema_sha256']), true),
                'Invalid source: ' . $name
            );
            $fields = $table['fields'];
            $this->assertTrue(
                count($fields) === count(array_unique($fields)) && in_array('id', $fields, true),
                'Invalid fields: ' . $name
            );
            foreach ($fields as $field) {
                $this->assertTrue(preg_match('/\A[a-z][a-z0-9_]*\z/D', $field) === 1, 'Invalid field name');
            }
            foreach (['classification', 'relationship', 'proposed_deletion', 'proposed_export'] as $key) {
                $this->assertTrue(is_string($table[$key]) && trim($table[$key]) !== '', 'Missing classification: ' . $name . '/'
                    . $key);
            }
        }
    }

    /**
     * Check installed column inventories using Moodle's test database only.
     */
    public function test_installed_schema(): void {
        global $DB;
        foreach ($this->inventory()['tables'] as $name => $table) {
            $this->assertTrue($DB->get_manager()->table_exists(new \xmldb_table($name)), $name . ': table missing');
            $actual = array_keys($DB->get_columns($name));
            $expected = $table['fields'];
            sort($actual);
            sort($expected);
            $this->assertSame($expected, $actual, $name . ': column inventory changed');
        }
    }
}
