@echo off
title BeamLink printer setup
set "BEAMLINK_SELF=%~f0"
powershell -NoProfile -ExecutionPolicy Bypass -Command "iex ((Get-Content -Raw -LiteralPath $env:BEAMLINK_SELF) -split ('#POWER' + 'SHELL#'))[1]"
if not defined BEAMLINK_PRINTER pause
exit /b
#POWERSHELL#
# Makes this PC print receipts from the website without a print window:
# picks the receipt printer, the A4 printer and the cash box, and puts "BeamLink Till" on the desktop.
# For the print shop it only picks the printer for the customers' tickets, and leaves the rest of the PC alone.
$ErrorActionPreference = 'Stop'
$url = '{{URL}}'
$start = '{{START}}'
$for = '{{FOR}}'
try {
    Write-Host "`n  BeamLink printer setup`n" -ForegroundColor Cyan
    $likely = 'receipt|thermal|TM-|xprinter|rongta|bixolon|star |80 ?mm|58 ?mm|pos[- _]?\d|\bM\d{3}\b'
    function Get-Printers($except) {
        Get-CimInstance Win32_Printer | Where-Object { $_.Name -notmatch 'PDF|XPS|OneNote|Fax' -and $_.Name -ne $except } |
            Sort-Object @{ Expression = { "$($_.Name) $($_.DriverName)" -match $likely }; Descending = $true }, Name
    }
    # A receipt printer with its own network plug or Wi-Fi. Windows asks for permission to add it.
    function Add-NetworkReceiptPrinter($address) {
        $client = New-Object Net.Sockets.TcpClient
        try { $answers = $client.ConnectAsync($address, 9100).Wait(4000) } catch { $answers = $false } finally { $client.Close() }
        if (-not $answers) {
            Write-Host "  No receipt printer answers at $address. Check that it is on, and on the same network as this PC." -ForegroundColor Yellow
            return
        }
        $name = "Receipt printer $address"
        $code = "`$ErrorActionPreference = 'Stop'; if (-not (Get-PrinterDriver -Name 'Generic / Text Only' -ErrorAction SilentlyContinue)) { Add-PrinterDriver -Name 'Generic / Text Only' }; " +
            "if (-not (Get-PrinterPort -Name 'BeamLink $address' -ErrorAction SilentlyContinue)) { Add-PrinterPort -Name 'BeamLink $address' -PrinterHostAddress '$address' -PortNumber 9100 }; " +
            "if (-not (Get-Printer -Name '$name' -ErrorAction SilentlyContinue)) { Add-Printer -Name '$name' -DriverName 'Generic / Text Only' -PortName 'BeamLink $address' }"
        $code = [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($code))
        try { Start-Process powershell "-NoProfile -ExecutionPolicy Bypass -EncodedCommand $code" -Verb RunAs -Wait -WindowStyle Hidden } catch { }
        $added = Get-CimInstance Win32_Printer | Where-Object { $_.Name -eq $name }
        if (-not $added) { Write-Host '  Windows did not add it. Say Yes when Windows asks for permission.' -ForegroundColor Yellow }
        $added
    }
    function Select-Printer($question, $except, [bool]$receipt) {
        while ($true) {
            $list = @(Get-Printers $except)
            Write-Host "`n  $question"
            for ($i = 0; $i -lt $list.Count; $i++) { Write-Host ("   {0}. {1}" -f ($i + 1), $list[$i].Name) }
            Write-Host '   N. Add one that is on the network'
            if (-not $receipt) { Write-Host '   Just Enter for none' }
            $answer = "$(Read-Host "`n  Type the number or N, and press Enter")".Trim()
            $number = 0
            if ([int]::TryParse($answer, [ref]$number) -and $number -ge 1 -and $number -le $list.Count) { return $list[$number - 1] }
            if ($answer -eq '' -and -not $receipt) { return $null }
            if ($answer -ne 'n') { Write-Host '  That is not in the list.' -ForegroundColor Yellow; continue }
            $address = ''
            if ($receipt) {
                Write-Host "`n  Its address is on the paper that comes out when you hold its FEED button while switching it on."
                $address = "$(Read-Host '  Type it, for example 192.168.1.50 (just Enter to let Windows search)')".Trim()
            }
            if ($address -match '^[A-Za-z0-9][A-Za-z0-9.-]*$') {
                $added = Add-NetworkReceiptPrinter $address
                if ($added) { return $added }
            } elseif ($address -eq '') {
                Write-Host "`n  Windows is searching. Choose the printer in its window and finish there."
                Start-Process rundll32.exe 'printui.dll,PrintUIEntry /il' -Wait
            } else {
                Write-Host '  That is not a network address.' -ForegroundColor Yellow
            }
        }
    }

    # The cash box: '' for none, 'printer', or the port of its own cable.
    $a4 = $null
    $drawer = ''
    if ($env:BEAMLINK_PRINTER) {
        $printer = Get-Printers | Where-Object { $_.Name -eq $env:BEAMLINK_PRINTER } | Select-Object -First 1
        if (-not $printer) { throw 'That is not one of the printers. Run this again.' }
        $a4 = Get-Printers $printer.Name | Where-Object { $_.Name -eq $env:BEAMLINK_A4 } | Select-Object -First 1
        $drawer = "$env:BEAMLINK_DRAWER"
    } elseif ($for -eq 'tickets') {
        $printer = Select-Printer 'Which one prints the tickets for customers? It must be a receipt (till roll) printer.' '' $true
    } else {
        $printer = Select-Printer 'Which one is the receipt printer?' '' $true
        $a4 = Select-Printer 'Which one prints A4 invoices and reports?' $printer.Name $false
        Write-Host "`n  Where does the cable of the cash box go?`n   1. Into the receipt printer`n   2. Into this PC`n   Just Enter for no cash box"
        $drawer = switch ("$(Read-Host "`n  Type the number and press Enter")".Trim()) { '1' { 'printer' } '2' { 'pc' } default { '' } }
        if ($drawer -eq 'pc') {
            $ports = @([IO.Ports.SerialPort]::GetPortNames() | Sort-Object -Unique)
            $drawer = ''
            if ($ports.Count -eq 0) {
                Write-Host '  Windows does not see a cash box. Plug its cable in, install the driver that came with it, then run this again.' -ForegroundColor Yellow
            } elseif ($ports.Count -eq 1) {
                $drawer = $ports[0]
            } else {
                Write-Host "`n  Which one is the cash box?"
                for ($i = 0; $i -lt $ports.Count; $i++) { Write-Host ("   {0}. {1}" -f ($i + 1), $ports[$i]) }
                $number = 0
                if ([int]::TryParse("$(Read-Host "`n  Type its number and press Enter")", [ref]$number) -and $number -ge 1 -and $number -le $ports.Count) { $drawer = $ports[$number - 1] }
            }
        }
    }

    # Windows sometimes leaves a printer marked offline after the cable was out.
    if ($printer.WorkOffline) {
        try { Set-CimInstance -InputObject $printer -Property @{ WorkOffline = $false } } catch { Write-Host '  Windows says this printer is offline. Check that it is on and the cable is in.' -ForegroundColor Yellow }
    }
    # A small helper: the website cannot open the cash box or choose a printer, so it asks this.
    $folder = Join-Path $env:LOCALAPPDATA 'BeamLinkHelper'
    New-Item -ItemType Directory -Force $folder | Out-Null
    # This PC can be a till and a print shop, set up one after the other.
    $kept = $null
    try { $kept = Get-Content -Raw -Encoding UTF8 (Join-Path $folder 'settings.json') -ErrorAction Stop | ConvertFrom-Json } catch { }
    $window = ''
    if ($for -eq 'tickets') {
        $settings = @{ ticket = $printer.Name }
        foreach ($name in 'receipt', 'window', 'drawer', 'site', 'browser') { if ($kept.$name) { $settings[$name] = $kept.$name } }
    } else {
    # Otherwise Windows changes the default to whichever printer was used last.
    Set-ItemProperty 'HKCU:\Software\Microsoft\Windows NT\CurrentVersion\Windows' LegacyDefaultPrinterMode 1 -Type DWord
    $result = Invoke-CimMethod -InputObject $printer -MethodName SetDefaultPrinter
    if ($result.ReturnValue -ne 0) { throw "Windows would not make $($printer.Name) the default printer." }

    $browser = foreach ($exe in 'chrome.exe', 'msedge.exe') {
        foreach ($root in 'HKCU:', 'HKLM:') {
            $path = (Get-ItemProperty "$root\Software\Microsoft\Windows\CurrentVersion\App Paths\$exe" -ErrorAction SilentlyContinue).'(default)'
            if ($path -and (Test-Path -LiteralPath $path.Trim('"'))) { $path.Trim('"') }
        }
    }
    $browser = @($browser)[0]
    if (-not $browser) { throw 'Install Google Chrome, then run this again.' }

    # Each A4 printer has its own window, so choosing another one here really changes it.
    $window = 'BeamLinkA4-' + ($a4.Name -replace '[^A-Za-z0-9]', '')
    $settings = @{ receipt = $printer.Name; window = $window; drawer = $drawer; site = ($url -replace '/sales$', '/'); browser = $browser; ticket = $printer.Name }
    if ($kept.ticket -and @(Get-Printers).Name -contains $kept.ticket) { $settings.ticket = $kept.ticket }
    }
    $settings | ConvertTo-Json | Set-Content (Join-Path $folder 'settings.json') -Encoding UTF8
    @'
param([string]$link)
$ErrorActionPreference = 'Stop'
$folder = Split-Path -Parent $MyInvocation.MyCommand.Path
try {
    $settings = Get-Content -Raw -Encoding UTF8 (Join-Path $folder 'settings.json') | ConvertFrom-Json
    $open = [byte[]](27, 112, 0, 25, 250, 27, 112, 1, 25, 250)
    function Send-Raw($name, [byte[]]$bytes) {
        $source = @"
using System;
using System.Runtime.InteropServices;
public static class BeamLinkRaw {
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    class Doc { public string Name; public string File; public string Type; }
    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool OpenPrinter(string name, out IntPtr printer, IntPtr defaults);
    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)] static extern int StartDocPrinter(IntPtr printer, int level, [In] Doc doc);
    [DllImport("winspool.drv", SetLastError = true)] static extern bool StartPagePrinter(IntPtr printer);
    [DllImport("winspool.drv", SetLastError = true)] static extern bool WritePrinter(IntPtr printer, byte[] bytes, int count, out int written);
    [DllImport("winspool.drv")] static extern bool EndPagePrinter(IntPtr printer);
    [DllImport("winspool.drv")] static extern bool EndDocPrinter(IntPtr printer);
    [DllImport("winspool.drv")] static extern bool ClosePrinter(IntPtr printer);
    public static void Send(string name, byte[] bytes) {
        IntPtr printer; int written;
        if (!OpenPrinter(name, out printer, IntPtr.Zero)) throw new Exception("Windows cannot open the printer " + name);
        try {
            if (StartDocPrinter(printer, 1, new Doc { Name = "BeamLink", Type = "RAW" }) == 0) throw new Exception("The printer did not accept the job");
            StartPagePrinter(printer);
            if (!WritePrinter(printer, bytes, bytes.Length, out written)) throw new Exception("The printer did not take the code");
            EndPagePrinter(printer);
            EndDocPrinter(printer);
        } finally { ClosePrinter(printer); }
    }
}
"@
        # Building it once makes the cash box open faster every time after.
        $dll = Join-Path $folder 'raw.dll'
        if (-not (Test-Path $dll)) { try { Add-Type -TypeDefinition $source -OutputAssembly $dll } catch { } }
        try { Add-Type -Path $dll } catch { Add-Type -TypeDefinition $source }
        [BeamLinkRaw]::Send($name, $bytes)
    }
    # The customer's ticket: the reference, the shop's name, then what the job is, one per line.
    # Only plain letters are let through, so a link can never give the printer other orders.
    function Get-Ticket([string]$packed) {
        $packed = $packed.Replace('-', '+').Replace('_', '/')
        $text = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($packed + '=' * ((4 - $packed.Length % 4) % 4)))
        $lines = @(($text -split "`n") | ForEach-Object { $_ -replace '[^\x20-\x7e]', '' })
        $reference = $lines[0]
        if ($reference -notmatch '^[A-Za-z0-9-]{3,30}$') { throw 'That is not a job reference.' }
        $ascii = [Text.Encoding]::ASCII
        $bytes = [byte[]](27, 64, 27, 97, 1, 27, 69, 1) + $ascii.GetBytes("$($lines[1])`n") + [byte[]](27, 69, 0) + $ascii.GetBytes("Pay at the till with this ticket`n`n")
        $bytes += [byte[]](29, 33, 17) + $ascii.GetBytes("$reference`n") + [byte[]](29, 33, 0, 10)
        $bytes += [byte[]](29, 104, 90, 29, 119, 2, 29, 72, 0, 29, 107, 73, ($reference.Length + 2)) + $ascii.GetBytes("{B$reference")
        $bytes += [byte[]](10, 10, 27, 97, 0) + $ascii.GetBytes((($lines | Select-Object -Skip 2) -join "`n") + "`n")
        # Room to tear it off, and a cut where the printer can.
        [byte[]]($bytes + [byte[]](27, 100, 7, 29, 86, 66, 0))
    }
    if ($link -match '^beamlink:drawer/?$' -and $settings.drawer -match '^COM\d+$') {
        $port = New-Object IO.Ports.SerialPort $settings.drawer, 9600
        $port.WriteTimeout = 3000
        $port.Open()
        try { $port.Write($open, 0, $open.Length); Start-Sleep -Milliseconds 300 } finally { $port.Close() }
    } elseif ($link -match '^beamlink:drawer/?$') {
        Send-Raw $settings.receipt $open
    } elseif ($link -match '^beamlink:ticket/([A-Za-z0-9_-]{4,1900})$') {
        $packed = $matches[1]
        Send-Raw $(if ($settings.ticket) { $settings.ticket } else { $settings.receipt }) (Get-Ticket $packed)
    } elseif ($link -match '^beamlink:a4/([A-Za-z0-9/_.?=&%-]+)$' -and $matches[1] -notmatch '\.\.|^/') {
        Start-Process $settings.browser "--no-first-run --no-default-browser-check --user-data-dir=`"$env:LOCALAPPDATA\$($settings.window)`" `"$($settings.site)$($matches[1])#print`""
    }
} catch {
    "$(Get-Date -Format s) $($_.Exception.Message)" | Add-Content (Join-Path $folder 'problems.txt')
}
'@ | Set-Content (Join-Path $folder 'helper.ps1') -Encoding UTF8
    # Runs it without a black window flashing up, and only for links it knows.
    @'
Set check = New RegExp
check.Pattern = "^beamlink:[A-Za-z0-9/_.?=&%-]+$"
link = WScript.Arguments(0)
folder = CreateObject("Scripting.FileSystemObject").GetParentFolderName(WScript.ScriptFullName)
If check.Test(link) Then CreateObject("WScript.Shell").Run "powershell -NoProfile -ExecutionPolicy Bypass -File """ & folder & "\helper.ps1"" """ & Replace(link, "%", "%%") & """", 0, False
'@ | Set-Content (Join-Path $folder 'helper.vbs') -Encoding Unicode
    $class = 'HKCU:\Software\Classes\beamlink'
    New-Item -Force "$class\shell\open\command" | Out-Null
    Set-ItemProperty $class '(default)' 'URL:BeamLink'
    Set-ItemProperty $class 'URL Protocol' ''
    Set-ItemProperty "$class\shell\open\command" '(default)' "`"$env:SystemRoot\System32\wscript.exe`" `"$folder\helper.vbs`" `"%1`""

    if ($for -eq 'tickets') {
        Write-Host "`n  Done. Customers' tickets now print on: $($printer.Name)" -ForegroundColor Green
        Write-Host '  Go back to the website and press "Print a test ticket".'
        if (-not $env:BEAMLINK_PRINTER) { Read-Host "`n  Press Enter to close" | Out-Null }
        return
    }

    function New-Profile($name, $settings) {
        $path = Join-Path $env:LOCALAPPDATA "$name\Default"
        if (Test-Path (Join-Path $path 'Preferences')) { return }
        New-Item -ItemType Directory -Force $path | Out-Null
        # Chrome cannot read a file that starts with a byte order mark.
        [IO.File]::WriteAllText((Join-Path $path 'Preferences'), ($settings | ConvertTo-Json -Depth 10 -Compress))
    }
    function New-Icon($name, $arguments) {
        $file = Join-Path ([Environment]::GetFolderPath('Desktop')) "$name.lnk"
        $shortcut = (New-Object -ComObject WScript.Shell).CreateShortcut($file)
        $shortcut.TargetPath = $browser
        $shortcut.Arguments = $arguments
        $shortcut.Save()
        $file
    }

    # The till may ask the helper without a question each time.
    $origin = ([Uri]$start).GetLeftPart([UriPartial]::Authority)
    New-Profile 'BeamLinkTill' @{ protocol_handler = @{ allowed_origin_protocol_pairs = @{ $origin = @{ beamlink = $true } } } }
    $has = "a4=$([int][bool]$a4)&drawer=$([int]($drawer -ne ''))&tickets=1"
    $file = New-Icon 'BeamLink Till' "--kiosk-printing --no-first-run --no-default-browser-check --user-data-dir=`"$env:LOCALAPPDATA\BeamLinkTill`" `"$start`?$has`""

    if ($a4) {
        # Its own window, where the A4 printer is already chosen.
        $chosen = @{ version = 2; recentDestinations = @(@{ id = $a4.Name; origin = 'local'; account = ''; capabilities = $null; displayName = $a4.Name; extensionId = ''; extensionName = '' }) } | ConvertTo-Json -Depth 5 -Compress
        New-Profile $window @{ printing = @{ print_preview_sticky_settings = @{ appState = $chosen } } }
        New-Icon 'BeamLink A4' "--no-first-run --no-default-browser-check --user-data-dir=`"$env:LOCALAPPDATA\$window`" `"$url`"" | Out-Null
    }

    Write-Host "`n  Done. Receipts now print on: $($printer.Name)" -ForegroundColor Green
    if ($a4) { Write-Host "  A4 invoices and reports print on: $($a4.Name)" -ForegroundColor Green }
    if ($drawer) { Write-Host '  The cash box opens after each cash sale.' -ForegroundColor Green }
    Write-Host '  Close any till window that is still open. Always open the till with "BeamLink Till" on the desktop.'
    if ($drawer -and -not $env:BEAMLINK_PRINTER) {
        Write-Host "`n  Opening the cash box now to check it..."
        Start-Process 'beamlink:drawer'
    }
    if (-not $env:BEAMLINK_PRINTER) { Start-Process $file }
} catch {
    Write-Host "`n  $($_.Exception.Message)" -ForegroundColor Red
    if ($env:BEAMLINK_PRINTER) { exit 1 }
}
