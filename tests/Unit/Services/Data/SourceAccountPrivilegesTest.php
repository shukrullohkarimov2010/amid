<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Data;

use App\Services\Data\OneCMysqlProbe;
use PHPUnit\Framework\TestCase;

/**
 * Третий рубеж защиты подключённой базы — права самой учётной записи.
 *
 * Сеанс переведён в режим чтения, и каждый запрос проверяет сторож, но запись обязана быть невозможна
 * и на уровне СУБД. Проба подключения называет права на изменение прямо: прежний ответ «только для
 * чтения» не зависел от учётной записи и при подключении под root был неправдой.
 */
final class SourceAccountPrivilegesTest extends TestCase
{
    public function test_a_select_only_account_has_no_write_privileges(): void
    {
        $this->assertSame([], OneCMysqlProbe::writePrivilegesIn([
            'GRANT SELECT ON `one_c_supermarkets`.* TO `reader`@`%`',
            'GRANT USAGE ON *.* TO `reader`@`%`',
        ]));
    }

    public function test_root_is_reported_with_the_dangerous_privileges(): void
    {
        $found = OneCMysqlProbe::writePrivilegesIn([
            'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, RELOAD, SHUTDOWN, PROCESS, FILE, SUPER ON *.* TO `root`@`localhost` WITH GRANT OPTION',
            'GRANT BINLOG_ADMIN,BACKUP_ADMIN,SYSTEM_USER ON *.* TO `root`@`localhost` WITH GRANT OPTION',
        ]);

        foreach (['INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'FILE', 'SUPER', 'GRANT OPTION'] as $privilege) {
            $this->assertContains($privilege, $found);
        }
    }

    public function test_all_privileges_counts_as_writing(): void
    {
        $this->assertSame(['ALL PRIVILEGES'], OneCMysqlProbe::writePrivilegesIn([
            'GRANT ALL PRIVILEGES ON `one_c_supermarkets`.* TO `app`@`%`',
        ]));
    }

    public function test_one_write_grant_among_read_grants_is_found(): void
    {
        $this->assertSame(['UPDATE'], OneCMysqlProbe::writePrivilegesIn([
            'GRANT SELECT ON `one_c_supermarkets`.* TO `app`@`%`',
            'GRANT UPDATE ON `one_c_supermarkets`.`catalog_stores` TO `app`@`%`',
        ]));
    }
}
