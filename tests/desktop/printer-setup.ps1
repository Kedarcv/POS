# Runs the printer setup on Windows with pretend printers that write to files, then prints a
# receipt, an A4 page and opens the cash box through what the setup installed.
$ErrorActionPreference = 'Stop'
Add-PrinterDriver -Name 'Generic / Text Only'
$out = @{ 'POS-80 test' = 'C:\receipt.out'; 'Office A4' = 'C:\a4.out' }
foreach ($name in $out.Keys) {
    Add-PrinterPort -Name $out[$name]
    Add-Printer -Name $name -DriverName 'Generic / Text Only' -PortName $out[$name]
}
Invoke-CimMethod -InputObject (Get-CimInstance Win32_Printer -Filter "Name='Office A4'") -MethodName SetDefaultPrinter | Out-Null

function Wait-Output($file, $what) {
    for ($i = 0; $i -lt 60; $i++) {
        Start-Sleep 1
        if ((Test-Path $file) -and (Get-Item $file).Length -gt 0) { Start-Sleep 2; return [IO.File]::ReadAllBytes($file) }
    }
    Get-ChildItem "$env:LOCALAPPDATA\BeamLinkHelper" | Out-String | Write-Host
    Get-Content "$env:LOCALAPPDATA\BeamLinkHelper\problems.txt" -ErrorAction SilentlyContinue | Write-Host
    throw "$what did not reach its printer."
}

# A pretend site: the start page prints like a receipt, the A4 page like an invoice.
$site = Join-Path $env:RUNNER_TEMP 'site'
New-Item -ItemType Directory -Force "$site\sales" | Out-Null
'<title>Receipt</title><p>RECEIPT 8.22</p><script>onload = () => print()</script>' | Set-Content "$site\till_pc.html"
'<title>Invoice</title><p>INVOICE A4</p><script>if (location.hash === "#print") { onload = () => print() }</script>' | Set-Content "$site\sales\invoice.html"
$server = Start-Process python "-m http.server 8099 --bind 127.0.0.1 --directory `"$site`"" -PassThru
Start-Sleep 3

$setup = Join-Path $env:RUNNER_TEMP "till's setup.cmd"
$text = (Get-Content -Raw app/Views/config/printer_setup.cmd).Replace('{{URL}}', 'http://127.0.0.1:8099/sales').Replace('{{START}}', 'http://127.0.0.1:8099/till_pc.html').Replace('{{FOR}}', 'till') -replace "`r?`n", "`r`n"
[IO.File]::WriteAllText($setup, $text)

$env:BEAMLINK_PRINTER = 'No such printer'
cmd /c "`"$setup`""
if ((Get-CimInstance Win32_Printer -Filter 'Default=TRUE').Name -eq 'POS-80 test') { throw 'A wrong name must not change the printer.' }

$env:BEAMLINK_PRINTER = 'POS-80 test'
$env:BEAMLINK_A4 = 'Office A4'
$env:BEAMLINK_DRAWER = 'printer'
cmd /c "`"$setup`""
if ((Get-CimInstance Win32_Printer -Filter 'Default=TRUE').Name -ne 'POS-80 test') { throw 'It is not the default printer.' }
$desktop = [Environment]::GetFolderPath('Desktop')
foreach ($icon in 'BeamLink Till', 'BeamLink A4') { if (-not (Test-Path "$desktop\$icon.lnk")) { throw "There is no $icon." } }

Start-Process "$desktop\BeamLink Till.lnk"
$receipt = [Text.Encoding]::ASCII.GetString((Wait-Output 'C:\receipt.out' 'The receipt'))
if ($receipt -notmatch 'RECEIPT') { throw "The receipt printed something else: $receipt" }
Write-Host 'Receipt: printed on the receipt printer without a print window.'

Remove-Item 'C:\receipt.out'
Start-Process 'beamlink:drawer'
$code = (Wait-Output 'C:\receipt.out' 'The cash box code') -join ' '
if ($code -ne '27 112 0 25 250 27 112 1 25 250') { throw "Wrong cash box code: $code" }
Write-Host 'Cash box: the printer got the opening code.'

# The A4 window shows a print window for a person to press Print. With kiosk printing it
# presses it by itself, which shows which printer was chosen.
Start-Process (Get-Content -Raw "$env:LOCALAPPDATA\BeamLinkHelper\settings.json" | ConvertFrom-Json).browser "--kiosk-printing --no-first-run --user-data-dir=`"$env:LOCALAPPDATA\BeamLinkA4-OfficeA4`" `"http://127.0.0.1:8099/sales/invoice.html#print`""
$a4 = [Text.Encoding]::ASCII.GetString((Wait-Output 'C:\a4.out' 'The A4 page'))
if ($a4 -notmatch 'INVOICE') { throw "The A4 page printed something else: $a4" }
Write-Host 'A4: the A4 printer was chosen, although the receipt printer is the default.'

# The link itself opens the A4 window at the right page, and nothing outside the site.
Get-Process chrome, msedge -ErrorAction SilentlyContinue | Stop-Process -Force
Start-Sleep 2
foreach ($link in 'beamlink:a4/sales/invoice.html', 'beamlink:a4//evil.example/x') {
    Start-Process $link
    Start-Sleep 8
}
$open = @(Get-CimInstance Win32_Process | Where-Object { $_.CommandLine -match 'BeamLinkA4' -and $_.CommandLine -match '#print' })
$open | Select-Object CommandLine | Format-List
if (@($open | Where-Object { $_.CommandLine -match '8099/sales/invoice\.html#print' }).Count -eq 0) { throw 'The A4 link did not open the page.' }
if (@($open | Where-Object { $_.CommandLine -match 'evil' }).Count -gt 0) { throw 'A link opened another site.' }
Get-Process chrome, msedge -ErrorAction SilentlyContinue | Stop-Process -Force
Stop-Process -Id $server.Id

# Now as a person does it, typing answers: a receipt printer on the network, the A4 printer
# from the list, and a cash box in the receipt printer. The network printer is pretend too.
$env:BEAMLINK_PRINTER = $env:BEAMLINK_A4 = $env:BEAMLINK_DRAWER = $null
$listener = Join-Path $env:RUNNER_TEMP 'printer.py'
@"
import socket, threading
s = socket.socket(); s.bind(('127.0.0.1', 9100)); s.listen(5)
def take(c):
    data = b''
    while True:
        part = c.recv(4096)
        if not part: break
        data += part
    if data: open(r'C:\network.out', 'ab').write(data)
while True:
    threading.Thread(target=take, args=(s.accept()[0],)).start()
"@ | Set-Content $listener
$network = Start-Process python "`"$listener`"" -PassThru
Start-Sleep 2
$names = @(Get-CimInstance Win32_Printer | Where-Object { $_.Name -notmatch 'PDF|XPS|OneNote|Fax' }).Name
Write-Host "Printers before: $($names -join ', ')"
$answers = Join-Path $env:RUNNER_TEMP 'answers.txt'
[IO.File]::WriteAllText($answers, "9`r`nn`r`nnot an address!`r`nn`r`n127.0.0.1`r`n2`r`n1`r`n`r`n")
cmd /c "`"$setup`" < `"$answers`""
$settings = Get-Content -Raw "$env:LOCALAPPDATA\BeamLinkHelper\settings.json" | ConvertFrom-Json
$settings | Format-List
if ($settings.receipt -ne 'Receipt printer 127.0.0.1' -or $settings.drawer -ne 'printer') { throw 'The answers were not kept.' }
$code = (Wait-Output 'C:\network.out' 'The cash box code over the network') -join ' '
if ($code -notmatch '27 112 0 25 250 27 112 1 25 250') { throw "Wrong cash box code: $code" }
Write-Host 'Network: the receipt printer was added by its address and got the cash box code.'

# A cash box on its own cable: there is none here, so it must try that port and say so.
$settings.drawer = 'COM77'
$settings | ConvertTo-Json | Set-Content "$env:LOCALAPPDATA\BeamLinkHelper\settings.json" -Encoding UTF8
Start-Process 'beamlink:drawer'
for ($i = 0; $i -lt 20 -and -not (Test-Path "$env:LOCALAPPDATA\BeamLinkHelper\problems.txt"); $i++) { Start-Sleep 1 }
$problem = Get-Content -Raw "$env:LOCALAPPDATA\BeamLinkHelper\problems.txt"
if ($problem -notmatch 'COM77') { throw "It did not try the cable: $problem" }
Write-Host 'Cable: the cash box code goes to its own port.'
Get-Process chrome, msedge -ErrorAction SilentlyContinue | Stop-Process -Force
Stop-Process -Id $network.Id

# The print shop's file: only the ticket printer, and nothing else on the PC changes.
$before = (Get-CimInstance Win32_Printer -Filter 'Default=TRUE').Name
$tickets = Join-Path $env:RUNNER_TEMP 'ticket setup.cmd'
[IO.File]::WriteAllText($tickets, $text.Replace("`$for = 'till'", "`$for = 'tickets'"))
Remove-Item 'C:\receipt.out' -ErrorAction SilentlyContinue
$list = @(Get-CimInstance Win32_Printer | Where-Object { $_.Name -notmatch 'PDF|XPS|OneNote|Fax' } |
    Sort-Object @{ Expression = { "$($_.Name) $($_.DriverName)" -match 'receipt|pos[- _]?\d' }; Descending = $true }, Name).Name
[IO.File]::WriteAllText($answers, "$([array]::IndexOf($list, 'POS-80 test') + 1)`r`n`r`n")
cmd /c "`"$tickets`" < `"$answers`""
$settings = Get-Content -Raw "$env:LOCALAPPDATA\BeamLinkHelper\settings.json" | ConvertFrom-Json
$settings | Format-List
if ($settings.ticket -ne 'POS-80 test' -or $settings.receipt -ne 'Receipt printer 127.0.0.1') { throw 'The ticket printer must be kept beside the receipt printer.' }
if ((Get-CimInstance Win32_Printer -Filter 'Default=TRUE').Name -ne $before) { throw 'The default printer must not change.' }
$packed = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes("PRINT-2026-012`nBEAMLINK`nCustomer: Moyo`nQuantity: 2$([char]27)p")).TrimEnd('=').Replace('+', '-').Replace('/', '_')
Start-Process "beamlink:ticket/$packed"
$ticket = [Text.Encoding]::GetEncoding(28591).GetString((Wait-Output 'C:\receipt.out' 'The ticket'))
if (-not $ticket.Contains([char]29 + 'kI' + [char]16 + '{BPRINT-2026-012')) { throw "The ticket has no barcode: $ticket" }
if (-not $ticket.Contains("Customer: Moyo`nQuantity: 2p`n")) { throw "The details are wrong, or an order got through: $ticket" }
Write-Host 'Ticket: printed with its barcode on the ticket printer, through a text-only driver.'
Write-Host 'All printer checks passed.'
