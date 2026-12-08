/*
 * Учётная запись «только чтение» для режима 2 (прямое подключение к базе BI на SQL Server).
 *
 * Выполняет администратор SQL Server (sysadmin) на сервере базы BI. Приложение этот скрипт не запускает.
 * ПАРОЛЬ ниже — подставьте свой, длинный и случайный; в репозиторий он не попадает.
 *
 * Что делает: логин без единого права на изменение. Запрет стоит в самой СУБД, поэтому он действует,
 * что бы ни прислало приложение: даже ошибка в коде не сможет ничего записать, изменить или удалить.
 */

USE [master];
GO

IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name = N'amid_ai_reader')
BEGIN
    CREATE LOGIN [amid_ai_reader] WITH PASSWORD = N'<<ПОДСТАВЬТЕ_ДЛИННЫЙ_СЛУЧАЙНЫЙ_ПАРОЛЬ>>',
        CHECK_POLICY = ON, CHECK_EXPIRATION = OFF, DEFAULT_DATABASE = [BI];
END
GO

USE [BI];
GO

IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'amid_ai_reader')
BEGIN
    CREATE USER [amid_ai_reader] FOR LOGIN [amid_ai_reader];
END
GO

/* Читать — можно. Только читать. */
ALTER ROLE [db_datareader] ADD MEMBER [amid_ai_reader];
GO

/* Запретить всё остальное явно: DENY сильнее любого случайно выданного GRANT. */
DENY INSERT, UPDATE, DELETE, ALTER, CONTROL, EXECUTE, REFERENCES, TAKE OWNERSHIP,
     CREATE TABLE, CREATE VIEW, CREATE PROCEDURE, CREATE FUNCTION, CREATE SCHEMA
    TO [amid_ai_reader];
GO

/* Не читать журналы и настройки сервера. */
USE [master];
GO
DENY VIEW ANY DATABASE TO [amid_ai_reader];
GO
USE [BI];
GO
GRANT CONNECT TO [amid_ai_reader];
GO

/*
 * ВАЖНО — связанный сервер боевой 1С [192.168.90.82].
 *
 * Продажи читаются через него (четырёхчастное имя Retail.dbo._Document445…). Запросы уходят на 1С
 * от имени того логина, который привязан к связанному серверу. Проверьте, что для amid_ai_reader
 * привязка (sp_addlinkedsrvlogin) указывает на учётную запись 1С ТОЛЬКО С ПРАВОМ ЧТЕНИЯ
 * (db_datareader в базе Retail) — иначе ограничение на стороне BI обходится через связанный сервер:
 *
 *   EXEC master.dbo.sp_addlinkedsrvlogin
 *        @rmtsrvname = N'192.168.90.82', @useself = N'False',
 *        @locallogin = N'amid_ai_reader',
 *        @rmtuser = N'<ЧИТАЮЩИЙ_ЛОГИН_1С>', @rmtpassword = N'<ПАРОЛЬ>';
 *
 * Проверка после настройки (должна завершиться ошибкой «permission denied»):
 *   EXECUTE AS LOGIN = 'amid_ai_reader';
 *   CREATE TABLE dbo.__probe(x int);   -- ожидается отказ
 *   REVERT;
 */
