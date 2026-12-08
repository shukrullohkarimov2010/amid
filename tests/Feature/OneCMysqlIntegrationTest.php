<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\UnsafeQueryException;
use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Data\OneCMysqlProbe;
use App\Services\Data\ReadOnlyQueryGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Прямое подключение к базе 1С.
 *
 * У 1С две двери: опубликованный HTTP-сервис и собственная база СУБД.
 * Проверяется вторая — и главным образом то, что она открыта только
 * на чтение.
 *
 * Запрет держится тремя способами: режим read only у сеанса, сторож
 * приложения перед каждым запросом и права учётной записи в самой СУБД.
 * Здесь проверяются первые два — третий проверяется на живой базе
 * командой настройки, потому что права заводятся не приложением.
 */
final class OneCMysqlIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_the_settings_page_offers_the_database_connection(): void
    {
        $this->actingAs($this->admin())
            ->get(route('one-c.index'))
            ->assertOk()
            ->assertSee('Обменная база (MySQL)')
            ->assertSee('mysql_host', false)
            ->assertSee('mysql_database', false)
            // Обещание режима чтения стоит на странице: под ним заводят
            // учётную запись, и обещание обязано быть видимым.
            ->assertSee('Только чтение', false);
    }

    public function test_the_connection_is_saved_with_the_password_encrypted(): void
    {
        $this->actingAs($this->admin())
            ->put(route('one-c.update'), [
                'base_url' => 'http://localhost/1c/hs',
                'test_method' => 'GET',
                'verify_ssl' => 1,
                'mysql_host' => '127.0.0.1',
                'mysql_port' => 3306,
                'mysql_database' => 'one_c_probe',
                'mysql_username' => 'one_c_reader',
                'mysql_password' => 'secret-password',
            ])
            ->assertRedirect(route('one-c.index'));

        $settings = OneCSetting::getActive();

        $this->assertNotNull($settings);
        $this->assertSame('one_c_probe', $settings->mysql_database);
        $this->assertSame('secret-password', $settings->mysql_password);

        // В таблице пароль лежит зашифрованным, а не как есть.
        $stored = (string) \DB::table('one_c_settings')
            ->where('id', $settings->getKey())
            ->value('mysql_password');

        $this->assertNotSame('secret-password', $stored);
        $this->assertNotEmpty($stored);
    }

    /**
     * Пустое поле пароля не стирает сохранённый.
     *
     * Форма показывает пароль звёздочками, и сохранение соседней настройки
     * иначе молча обнуляло бы доступ к базе.
     */
    public function test_an_empty_password_keeps_the_stored_one(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('one-c.update'), [
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => 1,
            'mysql_host' => '127.0.0.1',
            'mysql_database' => 'one_c_probe',
            'mysql_username' => 'one_c_reader',
            'mysql_password' => 'secret-password',
        ]);

        $this->actingAs($admin)->put(route('one-c.update'), [
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => 1,
            'mysql_host' => '127.0.0.1',
            'mysql_database' => 'one_c_probe',
            'mysql_username' => 'one_c_reader',
            'mysql_password' => '',
        ]);

        $this->assertSame('secret-password', OneCSetting::getActive()?->mysql_password);
    }

    /**
     * История подключений показывает и обменную базу.
     *
     * Каждая запись — это версия ВСЕХ настроек, а не одного подключения:
     * сохраняются они вместе. Пока в таблице стоял только HTTP-сервис,
     * история умалчивала о половине того, что в ней записано.
     */
    public function test_the_history_shows_the_exchange_database(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('one-c.update'), [
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => 1,
            'mysql_host' => '10.0.0.5',
            'mysql_port' => 3307,
            'mysql_database' => 'exchange_db',
            'mysql_username' => 'amid_reader',
            'mysql_password' => 'secret',
        ]);

        $this->actingAs($admin)
            ->get(route('one-c.index'))
            ->assertOk()
            ->assertSee('Обменная база')
            ->assertSee('10.0.0.5:3307/exchange_db')
            ->assertSee('amid_reader');
    }

    /** Незаполненная обменная база названа незаполненной, а не пустой ячейкой. */
    public function test_the_history_says_when_there_is_no_exchange_database(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('one-c.update'), [
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => 1,
        ]);

        $this->actingAs($admin)
            ->get(route('one-c.index'))
            ->assertOk()
            ->assertSee('не задана');
    }

    public function test_an_unconfigured_connection_is_reported_as_such(): void
    {
        OneCSetting::create([
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            // Модель требует явной проверки сертификата: правило её,
            // и обходить его в тесте значило бы проверять не ту модель.
            'verify_ssl' => true,
            'is_active' => true,
        ]);

        $result = app(OneCMysqlProbe::class)->probe(OneCSetting::getActive());

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('не настроено', $result['message']);
    }

    /**
     * Запись отклоняется сторожем приложения.
     *
     * Сторож тот же, что стоит перед витриной: одно правило на оба
     * источника. Пока правило записано дважды, копии расходятся —
     * в этом проекте так уже случалось.
     */
    public function test_a_write_is_refused_before_it_reaches_the_database(): void
    {
        $settings = OneCSetting::create([
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => true,
            'mysql_host' => '127.0.0.1',
            'mysql_database' => 'one_c_probe',
            'is_active' => true,
        ]);

        $probe = app(OneCMysqlProbe::class);

        $this->expectException(UnsafeQueryException::class);

        // До СУБД запрос не дойдёт: сторож стоит раньше соединения,
        // и недоступность базы на исход не влияет.
        $probe->select($settings, "INSERT INTO Catalog_Departments (Code) VALUES ('X')");
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writeStatements(): array
    {
        return [
            'вставка' => ["INSERT INTO Catalog_Nomenclature (Code) VALUES ('X')"],
            'обновление' => ['UPDATE Catalog_Nomenclature SET Price = 0'],
            'удаление' => ['DELETE FROM Catalog_Nomenclature'],
            'удаление таблицы' => ['DROP TABLE Catalog_Nomenclature'],
            'усечение' => ['TRUNCATE TABLE Catalog_Nomenclature'],
        ];
    }

    /**
     * @dataProvider writeStatements
     */
    public function test_the_guard_refuses_every_kind_of_write(string $sql): void
    {
        $this->expectException(UnsafeQueryException::class);

        app(ReadOnlyQueryGuard::class)->assertReadOnly($sql);
    }

    public function test_the_test_route_requires_saved_settings(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('one-c.mysql-test'))
            ->assertOk()
            ->assertJson(['success' => false]);
    }
}
