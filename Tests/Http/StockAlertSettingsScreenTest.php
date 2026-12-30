<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace StockAlert\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use StockAlert\StockAlert;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The stock alert card of the configuration page: what it accepts as addresses, and what it says when it
 * refuses them.
 */
final class StockAlertSettingsScreenTest extends WebIntegrationTestCase
{
    private const CONFIGURATION_URL = '/admin/module/StockAlert';

    private const CONFIGURATION_KEYS = [
        StockAlert::CONFIG_ENABLED,
        StockAlert::CONFIG_THRESHOLD,
        StockAlert::CONFIG_EMAILS,
        StockAlert::CONFIG_NOTIFY,
        StockAlert::CONFIG_NEWSLETTER,
        StockAlert::CONFIG_CONFIRMATION,
        StockAlert::CONFIG_PRICE_DROP_EXPIRATION_DAYS,
    ];

    private ?AdminSessionInjector $injector = null;

    /** @var array<string, ?string> */
    private array $previousConfiguration = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::CONFIGURATION_KEYS as $key) {
            $this->previousConfiguration[$key] = ConfigQuery::read($key);
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        ConfigQuery::write(StockAlert::CONFIG_EMAILS, 'before@example.com');
    }

    protected function tearDown(): void
    {
        // The transaction rolls the rows back, not the configuration cache of the process.
        foreach ($this->previousConfiguration as $key => $value) {
            if (null === $value) {
                ConfigQuery::create()->filterByName($key)->delete();
                continue;
            }

            ConfigQuery::write($key, $value);
        }

        $this->injector?->clear();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function acceptedAddresses(): iterable
    {
        yield 'one address' => [true, 'a@example.com', 'a@example.com'];
        yield 'two addresses' => [true, 'a@example.com,b@example.com', 'a@example.com,b@example.com'];
        yield 'a space after the comma' => [true, 'a@example.com, b@example.com', 'a@example.com,b@example.com'];
        yield 'no address when the alert is off' => [false, '', ''];
    }

    #[DataProvider('acceptedAddresses')]
    public function testTheAddressesAreSaved(bool $enabled, string $typed, string $saved): void
    {
        $this->save($enabled, $typed);

        self::assertSame($saved, ConfigQuery::read(StockAlert::CONFIG_EMAILS));
        self::assertStringNotContainsString('is not a valid email address', $this->pageAfterTheSave());
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function refusedAddresses(): iterable
    {
        yield 'no address when the alert is on' => [true, '', 'The Emails can not be empty'];
        yield 'not an address' => [true, 'a@example.com, nobody', "'nobody' is not a valid email address"];
        yield 'not an address, alert off' => [false, 'nobody', "'nobody' is not a valid email address"];
    }

    #[DataProvider('refusedAddresses')]
    public function testARefusedValueIsExplainedOnThePage(bool $enabled, string $typed, string $message): void
    {
        $this->save($enabled, $typed);

        self::assertSame('before@example.com', ConfigQuery::read(StockAlert::CONFIG_EMAILS), 'nothing is written');
        self::assertStringContainsString($message, $this->pageAfterTheSave());
    }

    public function testARefusedPriceDropSettingIsExplainedOnThePage(): void
    {
        $this->client->request('GET', self::CONFIGURATION_URL);
        $errorsBefore = $this->client->getCrawler()->filter('.invalid-feedback, .alert-danger')->count();

        $form = $this->client->getCrawler()->filter('#stockalert-price-drop-save')->form();
        $form['stockalert_price_drop_config_form[expiration_days]'] = '-1';
        $this->client->submit($form);

        $this->pageAfterTheSave();

        self::assertGreaterThan(
            $errorsBefore,
            $this->client->getCrawler()->filter('.invalid-feedback, .alert-danger')->count(),
        );
    }

    /**
     * The box governs the message to the administrators only: subscribers are told in every case.
     */
    public function testTheNotificationBoxNamesTheAdministrators(): void
    {
        $this->client->request('GET', self::CONFIGURATION_URL);

        $row = $this->client->getCrawler()->filter('input[name="stockalert_config_form[notify]"]')->ancestors()->first();

        self::assertStringContainsString('administrators', $row->text());
        self::assertStringNotContainsStringIgnoringCase('customers', $row->text());
    }

    private function save(bool $enabled, string $emails): void
    {
        $this->client->request('GET', self::CONFIGURATION_URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $form = $this->client->getCrawler()->filter('#stockalert-save')->form();
        $enabled ? $form['stockalert_config_form[enabled]']->tick() : $form['stockalert_config_form[enabled]']->untick();
        $form['stockalert_config_form[emails]'] = $emails;

        $this->client->submit($form);

        self::assertTrue($this->client->getResponse()->isRedirect());
    }

    private function pageAfterTheSave(): string
    {
        $this->client->request('GET', self::CONFIGURATION_URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $this->client->getCrawler()->filter('body')->text();
    }
}
