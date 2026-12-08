<#
    Регистрация планировщика Laravel в планировщике заданий Windows.

    Laravel-расписание (routes/console.php) само по себе ничего не запускает:
    оно лишь описывает, ЧТО и КОГДА делать, а вызывать `schedule:run` должен
    системный планировщик — раз в минуту. Без этой задачи ночная выгрузка
    из 1С в ClickHouse не выполняется никогда, и витрина остаётся такой,
    какой её оставила последняя ручная загрузка.

    Задача создаётся на уровне пользователя и прав администратора
    не требует. Скрипт идемпотентен: повторный запуск обновляет задачу,
    а не плодит копии.

    Запуск:
        powershell -ExecutionPolicy Bypass -File scripts\schedule-setup.ps1

    Проверка:
        Get-ScheduledTask -TaskName 'Amid-AI schedule:run'
        Get-Content storage\logs\schedule.log -Tail 20

    Удаление:
        Unregister-ScheduledTask -TaskName 'Amid-AI schedule:run' -Confirm:$false
#>

param(
    [string]$TaskName = 'Amid-AI schedule:run',
    [string]$Php = 'C:\OSPanel\modules\PHP-8.3\PHP\php.exe',
    [string]$ProjectPath = 'C:\OSPanel\home\Amid-AI'
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path $Php)) {
    throw "Не найден PHP: $Php. Укажите путь параметром -Php."
}
if (-not (Test-Path (Join-Path $ProjectPath 'artisan'))) {
    throw "Не найден artisan в $ProjectPath. Укажите путь параметром -ProjectPath."
}

# Вывод складывается в журнал проекта, а не теряется: задача выполняется
# без окна, и без журнала её отказ невидим.
$logDir = Join-Path $ProjectPath 'storage\logs'
if (-not (Test-Path $logDir)) {
    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
}
$log = Join-Path $logDir 'schedule.log'

# cmd /c нужен ради перенаправления вывода: Task Scheduler запускает
# программу, а не командную строку, и сам перенаправлять не умеет.
$arguments = '/c ""{0}" artisan schedule:run >> "{1}" 2>&1"' -f $Php, $log

$action = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument $arguments -WorkingDirectory $ProjectPath

# Раз в минуту и бесконечно: именно этого ждёт Laravel — он сам решает,
# наступило ли время конкретной команды.
# Длительность повтора конечна намеренно: [TimeSpan]::MaxValue планировщик
# Windows отвергает как выходящую за диапазон. Десять лет — заведомо больше
# срока жизни установки, а задача переживает перезагрузки сама.
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date) `
    -RepetitionInterval (New-TimeSpan -Minutes 1) `
    -RepetitionDuration (New-TimeSpan -Days 3650)

$settings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Hours 4)

if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
    Write-Output "Прежняя задача удалена."
}

Register-ScheduledTask -TaskName $TaskName `
    -Action $action -Trigger $trigger -Settings $settings `
    -Description 'Вызывает php artisan schedule:run раз в минуту: ночная выгрузка 1С в ClickHouse и еженедельная полная перезагрузка.' | Out-Null

Write-Output "Задача «$TaskName» зарегистрирована."
Write-Output "PHP:     $Php"
Write-Output "Проект:  $ProjectPath"
Write-Output "Журнал:  $log"
