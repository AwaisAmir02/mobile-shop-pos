# Builds HisabPrintAgent.exe with the C# compiler that ships with Windows (.NET Framework 4.x),
# then signs it when a code-signing certificate is available. See README.md.
#
#   powershell -ExecutionPolicy Bypass -File build.ps1
#   powershell -ExecutionPolicy Bypass -File build.ps1 -Sign -Thumbprint <cert thumbprint>
param(
    [switch]$Sign,
    [string]$Thumbprint = '',
    [string]$TimestampUrl = 'http://timestamp.sectigo.com',
    [string]$Out = "$PSScriptRoot\dist\HisabPrintAgent.exe"
)

$ErrorActionPreference = 'Stop'
$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
if (-not (Test-Path $csc)) { throw ".NET Framework 4 compiler not found at $csc" }

New-Item -ItemType Directory -Force (Split-Path $Out) | Out-Null
& $csc -nologo -target:exe -platform:anycpu -optimize+ "-out:$Out" -r:System.ServiceProcess.dll -r:System.Web.Extensions.dll "$PSScriptRoot\HisabPrintAgent.cs"
if ($LASTEXITCODE -ne 0) { throw "Build failed" }
Write-Host "Built $Out"

if ($Sign) {
    # signtool comes with the Windows SDK. The certificate is on the owner's hardware token or
    # cloud signing account (see README.md); its thumbprint picks it from the certificate store.
    $signtool = Get-ChildItem "${env:ProgramFiles(x86)}\Windows Kits\10\bin\*\x64\signtool.exe" | Sort-Object FullName | Select-Object -Last 1
    if (-not $signtool) { throw "signtool.exe not found: install the Windows SDK signing tools" }
    $args = @('sign', '/fd', 'SHA256', '/tr', $TimestampUrl, '/td', 'SHA256')
    if ($Thumbprint) { $args += @('/sha1', $Thumbprint) } else { $args += '/a' }
    & $signtool.FullName @args $Out
    if ($LASTEXITCODE -ne 0) { throw "Signing failed" }
    & $signtool.FullName verify /pa $Out
}
