<?php declare(strict_types=1);

namespace TaxmodSales\Tests\Core;

use PHPUnit\Framework\TestCase;

/**
 * The plugin has one version number. Plugin::VERSION was a literal of its own and stayed at 0.0.43 from release 0.0.44 to
 * 0.0.48: the page head showed the old number and the roles of a release (SalesService::ROLES_ADOPTED) were keyed to it.
 */
final class VersionTest extends TestCase
{
    public function testHeaderAndConstantOfThePluginFileAgree(): void
    {
        $file = (string) file_get_contents(dirname(__DIR__, 2) . '/wp_tax_log_sales.php');

        self::assertSame(1, preg_match('/^ \* Version:\s*([0-9A-Za-z.-]+)\s*$/m', $file, $header));
        self::assertSame(1, preg_match("/define\('TAXMOD_SALES_VERSION', '([0-9A-Za-z.-]+)'\);/", $file, $constant));
        self::assertSame($header[1], $constant[1]);
    }

    public function testNoSecondNumberInTheSources(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Plugin.php');

        self::assertSame(1, preg_match('/const VERSION\s*=\s*\\\\TAXMOD_SALES_VERSION;/', $plugin));
    }
}
