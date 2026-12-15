<?php

use PHPUnit\Framework\TestCase;

class PackageTest extends TestCase
{
    private const MODULE = __DIR__ . '/../paystack';

    private function classVersion(): string
    {
        $this->assertSame(1, preg_match("/\\\$this->version = '([0-9.]+)';/", file_get_contents(self::MODULE . '/paystack.php'), $m));

        return $m[1];
    }

    public function testClassVersionMatchesConfigXml()
    {
        $xml = simplexml_load_file(self::MODULE . '/config.xml');

        $this->assertSame($this->classVersion(), (string) $xml->version);
    }

    public function testNoUpgradeScriptIsNewerThanTheModule()
    {
        // Core only runs upgrade scripts up to the class version.
        $scripts = glob(self::MODULE . '/upgrade/upgrade-*.php');
        $this->assertNotEmpty($scripts);
        foreach ($scripts as $file) {
            $this->assertSame(1, preg_match('/upgrade-([0-9.]+)\.php$/', $file, $m));
            $this->assertTrue(version_compare($m[1], $this->classVersion(), '<='), basename($file));
            // Core calls upgrade_module_<version with underscores>; a mismatch fails the upgrade.
            $this->assertStringContainsString('function upgrade_module_' . str_replace('.', '_', $m[1]) . '(', file_get_contents($file), basename($file));
        }
    }

    /**
     * The stubs stay in every package: a file-copy upgrade from 1.3.2 or older must overwrite the old order-creating scripts.
     */
    public function testLegacyEntryPointsShipAsRedirectStubs()
    {
        foreach (array('validation.php', 'payment.php') as $stub) {
            $code = file_get_contents(self::MODULE . '/' . $stub);
            $this->assertStringNotContainsString('validateOrder', $code, $stub);
            $this->assertStringNotContainsString('require', $code, $stub);
            $this->assertStringContainsString("header('Location: ../../index.php?controller=order', true, 302);", $code, $stub);
        }
    }
}
