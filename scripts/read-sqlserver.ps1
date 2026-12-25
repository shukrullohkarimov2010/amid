$ErrorActionPreference = 'Stop'
$request = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String([Console]::ReadLine())) | ConvertFrom-Json
$connection = [System.Data.SqlClient.SqlConnectionStringBuilder]::new('ApplicationIntent=ReadOnly;Encrypt=True;Connect Timeout=15;Application Name=AMID retail import')
$connection['Data Source'] = "tcp:$($request.host),$($request.port)"
$connection['Initial Catalog'] = $request.database
$connection['User ID'] = $request.username
$connection['Password'] = $request.password
$connection['TrustServerCertificate'] = $request.trust

# Stream rows in .NET to avoid buffering whole weeks of receipts in PowerShell.
$references = @([System.Data.SqlClient.SqlConnection].Assembly.Location, 'System.Data.Common', 'System.Text.Json', 'System.Console', 'System.ComponentModel.Primitives', 'System.Text.RegularExpressions', 'System.Collections', 'System.Runtime', 'System.Text.Encoding.Extensions')
Add-Type -ReferencedAssemblies $references -IgnoreWarnings -WarningAction SilentlyContinue -TypeDefinition @"
using System;
using System.Data.SqlClient;
using System.Globalization;
using System.IO;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;

public static class RetailReader {
    public static void Run(string connection, string sql) {
        using var output = new StreamWriter(Console.OpenStandardOutput(), new UTF8Encoding(false), 262144);
        if (!Regex.IsMatch(sql, @"^\s*SELECT\b", RegexOptions.IgnoreCase) ||
            Regex.IsMatch(sql, @"(;|--|/\*|\b(INSERT|UPDATE|DELETE|MERGE|EXECUTE|EXEC|INTO|DROP|CREATE|ALTER|GRANT|TRUNCATE|DBCC|BACKUP|RESTORE|NEXT\s+VALUE)\b)", RegexOptions.IgnoreCase)) {
            throw new InvalidOperationException("Only SELECT");
        }
        try {
            using var db = new SqlConnection(connection);
            db.Open();
            using var command = new SqlCommand(sql, db);
            command.CommandTimeout = 900;
            using var reader = command.ExecuteReader();
            var fields = new string[reader.FieldCount];
            for (int i = 0; i < fields.Length; i++) fields[i] = reader.GetName(i);
            output.WriteLine(JsonSerializer.Serialize(fields));
            long count = 0;
            while (reader.Read()) {
                for (int i = 0; i < fields.Length; i++) {
                    var value = reader.GetValue(i);
                    fields[i] = value == DBNull.Value ? null
                        : value is Guid id ? id.ToString("D").ToUpperInvariant()
                        : value is bool bit ? (bit ? "1" : "0")
                        : value is DateTime date ? date.ToString("yyyy-MM-dd HH:mm:ss")
                        : Convert.ToString(value, CultureInfo.InvariantCulture);
                }
                output.WriteLine(JsonSerializer.Serialize(fields));
                count++;
            }
            output.WriteLine("END " + count);
        } catch (SqlException e) {
            output.WriteLine("ERR " + e.Number);
        }
    }
}
"@
[RetailReader]::Run($connection.ConnectionString, $request.sql)
