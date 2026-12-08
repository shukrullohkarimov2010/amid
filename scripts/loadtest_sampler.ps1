param(
    [string]$Out = "C:\OSPanel\home\Amid-AI\storage\logs\loadtest_resources.csv",
    [int]$Seconds = 300
)

# Раз в две секунды: загрузка процессора, память php/ollama/mysql, GPU.
"t,cpu_pct,php_procs,php_mb,ollama_mb,mysql_mb,free_mb,gpu_util,gpu_mem_mb" | Out-File -Encoding ascii $Out
$end = (Get-Date).AddSeconds($Seconds)

while ((Get-Date) -lt $end) {
    $cpu = (Get-Counter '\Processor(_Total)\% Processor Time' -ErrorAction SilentlyContinue).CounterSamples.CookedValue
    $php = Get-Process php -ErrorAction SilentlyContinue
    $ollama = Get-Process 'ollama*' -ErrorAction SilentlyContinue
    $mysql = Get-Process mysqld -ErrorAction SilentlyContinue
    $free = (Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory / 1024
    $gpu = & nvidia-smi --query-gpu=utilization.gpu,memory.used --format=csv,noheader,nounits 2>$null
    $g = ($gpu -split ',') | ForEach-Object { $_.Trim() }
    $phpMb = [int](($php | Measure-Object WorkingSet64 -Sum).Sum / 1MB)
    $olMb = [int](($ollama | Measure-Object WorkingSet64 -Sum).Sum / 1MB)
    $myMb = [int](($mysql | Measure-Object WorkingSet64 -Sum).Sum / 1MB)
    ("{0},{1:N0},{2},{3},{4},{5},{6:N0},{7},{8}" -f (Get-Date -Format 'HH:mm:ss'), $cpu, @($php).Count, $phpMb, $olMb, $myMb, $free, $g[0], $g[1]) | Out-File -Append -Encoding ascii $Out
    Start-Sleep -Seconds 1
}
