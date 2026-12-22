<?php

/**
 * Plan omnisyn-reset-demo-button, criteria 22 to 24: placement rules for the destructive and credential code, the
 * templates' filters and the README section.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\DemoPatientPurger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\StubTwig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoResetStaticTest extends TestCase
{
    private const NEW_TEMPLATES = ['omnisyn/demo_reset_result.html.twig'];
    private const ALLOWED_FILTERS = ['xlt', 'text', 'attr', 'attr_url'];

    private static function moduleDir(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn';
    }

    /**
     * @return list<string> paths relative to the module
     */
    private static function phpFiles(string $sub): array
    {
        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::moduleDir() . '/' . $sub, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $found[] = substr($file->getPathname(), strlen(self::moduleDir()) + 1);
            }
        }
        sort($found);
        return $found;
    }

    private static function read(string $relative): string
    {
        return (string) file_get_contents(self::moduleDir() . '/' . $relative);
    }

    /**
     * @return list<string> relative paths of module PHP files containing the pattern (comments included)
     */
    private static function filesMatching(string $pattern): array
    {
        $hits = [];
        foreach (self::phpFiles('src') as $file) {
            if (preg_match($pattern, self::read($file)) === 1) {
                $hits[] = $file;
            }
        }
        return $hits;
    }

    #[Test]
    public function theResetFilesExist(): void
    {
        foreach (['src/Provision/DemoResetService.php', 'src/Provision/DemoPatientPurger.php', 'src/Provision/QueryUtilsDemoPatientPurger.php', 'src/Provision/DemoUserResetter.php', 'src/Provision/DemoResetMode.php', 'src/Web/DemoResetController.php', 'public/reset_demo.php', 'templates/omnisyn/demo_reset_result.html.twig'] as $file) {
            $this->assertFileExists(self::moduleDir() . '/' . $file);
        }
    }

    #[Test]
    public function patientDeletesLiveOnlyInTheQueryUtilsPurger(): void
    {
        // The purger builds its DELETE statements from a table name, so the patient_data delete is the call that names it.
        $this->assertSame(['src/Provision/QueryUtilsDemoPatientPurger.php'], self::filesMatching('/DELETE\s+FROM\s+`?patient_data`?|deleteRows\([^;]*[\'"]patient_data[\'"]/i'));
        $this->assertSame([], array_values(array_diff(self::filesMatching('/\bDELETE\s+FROM\b/i'), [
            'src/Provision/QueryUtilsDemoPatientPurger.php',
            'src/Provision/QueryUtilsDemoModuleRowStore.php',
            'src/Provision/QueryUtilsDemoUserStore.php',
            'src/Panel/QueryUtilsEncounterPanelRepository.php',
        ])), 'DELETE statements are only for the stores');
    }

    #[Test]
    public function credentialAndAclCodeStaysInItsNamedClasses(): void
    {
        $this->assertSame(['src/Provision/QueryUtilsDemoUserStore.php'], self::filesMatching('/\bsetUserAro\b/'));
        $authHash = array_values(array_diff(self::filesMatching('/\bAuthHash\b/'), ['src/Provision/AuthHashPasswordHasher.php']));
        $this->assertSame([], array_values(array_filter($authHash, static fn (string $f): bool => !str_starts_with($f, 'src/Provision/QueryUtilsDemoUserStore.php'))), 'AuthHash is only for the hasher (and the store that verifies nothing)');
        $this->assertSame([], self::filesMatching('/password_hash\s*\(/'));
    }

    #[Test]
    public function userRowWritesAreOnlyInTheUserStores(): void
    {
        $hits = self::filesMatching('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?(users|users_secure|users_secure_history|`groups`)`?[\s(]/i');
        $this->assertSame([], array_values(array_diff($hits, ['src/Provision/QueryUtilsDemoUserStore.php'])), 'users and credentials are written only by the store');
    }

    #[Test]
    public function theResetEndpointNeverReadsTheEnvironmentOutsideTheFactoryAndTheReader(): void
    {
        $this->assertSame([], self::filesMatching('/\bgetenv\s*\(/') === ['src/Provision/ProcessEnvReader.php'] ? [] : ['getenv elsewhere']);
        $this->assertSame([], self::filesMatching('/\$_(GET|POST|REQUEST|ENV|SERVER|COOKIE|FILES)\b|\$GLOBALS\b|filter_input\s*\(/'));
        $entry = self::read('public/reset_demo.php');
        $this->assertStringNotContainsString('$_', $entry);
        $this->assertStringNotContainsString('getenv', $entry);
        $this->assertStringContainsString('declare(strict_types=1)', $entry);
    }

    #[Test]
    public function everyNewPhpFileHasStrictTypesAndTheLicenseHeader(): void
    {
        $files = array_merge(self::phpFiles('src'), self::phpFiles('public'));
        $this->assertNotSame([], $files);
        foreach ($files as $file) {
            $text = self::read($file);
            $this->assertStringContainsString('declare(strict_types=1);', $text, $file);
            $this->assertMatchesRegularExpression('#@license\s+https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3#', $text, $file . ' lacks the license tag');
            $this->assertDoesNotMatchRegularExpression('/\b(echo|print)\b\s/', (string) preg_replace('#/\*.*?\*/#s', '', $text), $file . ' prints');
        }
    }

    #[Test]
    public function theNewClassesAreFinalAndReadonlyValueTypesOrInterfaces(): void
    {
        foreach (['DemoResetService', 'DemoUserResetter', 'DemoOverrideCleaner', 'DemoResetResult', 'DemoResetOutcome', 'QueryUtilsDemoPatientPurger', 'EventAuditResetAuditor'] as $class) {
            $this->assertMatchesRegularExpression('/\bfinal\s+(readonly\s+)?class\s+' . $class . '\b/', self::read('src/Provision/' . $class . '.php'), $class);
        }
        $this->assertMatchesRegularExpression('/\bfinal\s+(readonly\s+)?class\s+DemoResetController\b/', self::read('src/Web/DemoResetController.php'));
    }

    #[Test]
    public function theResetControllerNeverUsesAnExceptionMessageAndTheCatchesNameTypes(): void
    {
        foreach (['src/Web/DemoResetController.php', 'src/Provision/DemoResetService.php', 'src/Provision/DemoUserResetter.php'] as $file) {
            $text = self::read($file);
            $this->assertStringNotContainsString('getMessage', $text, $file);
            $this->assertStringNotContainsString('getTraceAsString', $text, $file);
            $this->assertDoesNotMatchRegularExpression('/catch\s*\(\s*\\\\?(Throwable|Exception|Error)\b/', $text, $file . ' catches a broad type');
        }
    }

    #[Test]
    public function theLockIsReleasedInAFinallyAndNeverBlocksWaiting(): void
    {
        $service = self::read('src/Provision/DemoResetService.php');
        $this->assertMatchesRegularExpression('/finally\s*\{[^}]*release\s*\(/s', $service);
        $lock = self::read('src/Provision/QueryUtilsResetLock.php');
        $this->assertMatchesRegularExpression('/GET_LOCK\s*\(\s*\?\s*,\s*0\s*\)|GET_LOCK\([^)]*,\s*0\)/i', $lock, 'GET_LOCK with a zero timeout');
        $this->assertStringContainsString('omnisyn_demo_reset', $lock . self::read('src/Provision/DemoResetService.php'));
    }

    #[Test]
    public function theTemplatesUseOnlyTheAllowedFiltersAndNoRaw(): void
    {
        foreach (array_merge(self::NEW_TEMPLATES, ['omnisyn/settings.html.twig']) as $template) {
            $text = (string) file_get_contents(self::moduleDir() . '/templates/' . $template);
            $stripped = (string) preg_replace('/\{#.*?#\}/s', '', $text);
            preg_match_all('/\|\s*([a-z_]+)/', $stripped, $m);
            foreach (array_unique($m[1]) as $filter) {
                $this->assertContains($filter, self::ALLOWED_FILTERS, $template . ' uses |' . $filter);
            }
        }
    }

    #[Test]
    public function everyStringOutputInTheResultTemplateIsFilteredAndOnlyIntegerFieldsAreBare(): void
    {
        $text = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents(self::moduleDir() . '/templates/omnisyn/demo_reset_result.html.twig'));
        preg_match_all('/\{\{\s*(.*?)\s*\}\}/s', $text, $m);
        $this->assertNotSame([], $m[1]);
        foreach ($m[1] as $expression) {
            if (str_contains($expression, '|')) {
                continue;
            }
            $this->assertMatchesRegularExpression('/^(result\.[A-Za-z]+|count|setupHeader\(\))$/', $expression, 'unfiltered output {{ ' . $expression . ' }}');
        }
    }

    #[Test]
    public function theNewTemplatesCompileAndTheSettingsTemplateStillDoes(): void
    {
        $twig = StubTwig::create();
        foreach (array_merge(self::NEW_TEMPLATES, ['omnisyn/settings.html.twig', 'omnisyn/denied.html.twig']) as $template) {
            $this->assertSame($template, $twig->load($template)->getTemplateName());
        }
    }

    /**
     * @return string the README section from the "Reset demo" heading to the next heading of the same or higher level
     */
    private static function readmeSection(): string
    {
        $readme = self::read('README.md');
        if (preg_match('/^(#{1,6})\s+Reset demo\s*$/m', $readme, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return '';
        }
        $start = $m[0][1];
        $level = strlen($m[1][0]);
        $rest = substr($readme, $start + strlen($m[0][0]));
        if (preg_match('/^#{1,' . $level . '}\s+\S/m', $rest, $n, PREG_OFFSET_CAPTURE) === 1) {
            $rest = substr($rest, 0, $n[0][1]);
        }
        return $rest;
    }

    #[Test]
    public function theReadmeHasAResetDemoSectionThatSaysTheRequiredThingsInOrder(): void
    {
        $section = self::readmeSection();
        $this->assertNotSame('', $section, 'README.md has no "Reset demo" heading');
        $steps = [
            'only with the flag' => '/OMNISYN_SEED_DEMO=1/',
            'who may use it' => '/(manage_modules|same (access|permission|ACL)|settings page)/i',
            'what it deletes' => '/delete/i',
            'what it does not' => '/(does not|never|not touch|is kept|are kept)/i',
            'pids change' => '/\bpids?\b|patient ids?/i',
            'passwords reset' => '/OMNISYN_DEMO_PASSWORD/',
            'not as a demo user' => '/logged in as\s+(a |one of the )?`?demo/i',
            'not the volume reset' => '/OMNISYN_RESET_VOLUMES/',
        ];
        $previous = -1;
        foreach ($steps as $label => $pattern) {
            $this->assertSame(1, preg_match($pattern, $section, $m, PREG_OFFSET_CAPTURE), 'README section lacks: ' . $label);
            $offset = $m[0][1];
            $this->assertGreaterThanOrEqual($previous, $offset, 'README section says "' . $label . '" out of order');
            $previous = $offset;
        }
        $this->assertStringContainsString('demo', $section);
    }

    #[Test]
    public function theReadmeListsExactlyThePurgersCoveredTablesAndNamesTheAuditTablesAsKept(): void
    {
        $section = self::readmeSection();
        $this->assertNotSame('', $section);
        preg_match_all('/`([a-z_]+)`/', $section, $m);
        $ticked = array_unique($m[1]);
        foreach (DemoPatientPurger::COVERED_TABLES as $table) {
            $this->assertContains($table, $ticked, 'README does not list the covered table ' . $table);
        }
        foreach (['log', 'api_log'] as $kept) {
            $this->assertContains($kept, $ticked, 'README does not name ' . $kept . ' as kept');
            $this->assertContains($kept, DemoPatientPurger::NOT_COVERED_TABLES);
            $this->assertNotContains($kept, DemoPatientPurger::COVERED_TABLES);
        }
    }

    #[Test]
    public function theCoveredAndNotCoveredListsAreDisjointSortedAndWellFormed(): void
    {
        $covered = DemoPatientPurger::COVERED_TABLES;
        $not = DemoPatientPurger::NOT_COVERED_TABLES;
        $this->assertSame([], array_values(array_intersect($covered, $not)));
        $this->assertSame(array_values(array_unique($covered)), $covered, 'no duplicates');
        $this->assertSame(array_values(array_unique($not)), $not, 'no duplicates');
        foreach (array_merge($covered, $not) as $table) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $table);
        }
        foreach (['patient_data', 'billing', 'forms', 'form_encounter', 'pnotes', 'documents', 'uuid_registry', 'omnisyn_outbox', 'omnisyn_patient_sync'] as $must) {
            $this->assertContains($must, $covered, $must);
        }
        foreach (['log', 'log_comment_encrypt', 'api_log'] as $must) {
            $this->assertContains($must, $not, $must . ' is kept on purpose');
        }
        foreach (['external_encounters', 'external_procedures', 'documents_legal_detail', 'immunization_observation', 'medex_outgoing', 'medex_recalls', 'person_patient_link', 'contact', 'contact_address', 'contact_telecom', 'contact_relation', 'addresses', 'person', 'form_vital_details'] as $must) {
            $this->assertContains($must, $covered, $must . ' is covered by the purge');
        }
        $this->assertContains('phone_numbers', $not, 'phone_numbers.foreign_id is an owner id of another record kind');
        $this->assertNotContains('phone_numbers', $covered);
        foreach (['eye_mag', 'physical_exam', 'procedure_order'] as $form) {
            $this->assertContains($form, DemoPatientPurger::UNSUPPORTED_FORM_DIRS);
        }
        $prefixes = DemoPatientPurger::COVERED_TABLE_PREFIXES;
        $covering = array_filter($prefixes, static fn (string $prefix): bool => str_starts_with('form_vitals', $prefix));
        $this->assertNotSame([], $covering, 'per-form data tables such as form_vitals are covered through a prefix');
        $this->assertSame([], array_filter($prefixes, static fn (string $prefix): bool => !str_ends_with($prefix, '_') || str_starts_with('omnisyn_outbox', $prefix) || str_starts_with('patient_data', $prefix)), 'a prefix ends in an underscore and covers no other listed table');
    }
}
