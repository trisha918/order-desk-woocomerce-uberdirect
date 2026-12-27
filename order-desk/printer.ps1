param(
    [Parameter(Mandatory=$true)][string]$Endpoint,
    [Parameter(Mandatory=$true)][string]$Branch,
    [Parameter(Mandatory=$true)][string]$Printer
)
$ErrorActionPreference = 'Stop'
if (-not $Endpoint.StartsWith('https://') -and -not ([uri]$Endpoint).IsLoopback) {
    throw 'Use HTTPS for the print endpoint.'
}
Add-Type -AssemblyName System.Drawing
$device = New-Object System.Drawing.Printing.PrintDocument
$device.PrinterSettings.PrinterName = $Printer
if (-not $device.PrinterSettings.IsValid) { throw 'Printer not found.' }
$device.PrintController = New-Object System.Drawing.Printing.StandardPrintController
$device.DefaultPageSettings.Margins = New-Object System.Drawing.Printing.Margins(12,12,12,12)
$font = New-Object System.Drawing.Font('Tahoma', 11)
$bold = New-Object System.Drawing.Font('Tahoma', 13, [System.Drawing.FontStyle]::Bold)
$format = New-Object System.Drawing.StringFormat
$format.Alignment = [System.Drawing.StringAlignment]::Near
$secret = Read-Host 'Branch print key' -AsSecureString
$headers = @{'X-Order-Desk-Key' = [System.Net.NetworkCredential]::new('', $secret).Password}

function Request-Job($body) {
    $body.branch = $Branch
    $payload = ConvertTo-Json $body -Compress
    Invoke-RestMethod -Uri $Endpoint -Method Post -Headers $headers -ContentType 'application/json; charset=utf-8' -Body $payload -TimeoutSec 20 -MaximumRedirection 0
}

$device.add_PrintPage({
    param($sender, $event)
    $area = $event.MarginBounds
    $top = $area.Top
    while ($script:index -lt $script:lines.Count) {
        $line = $script:lines[$script:index]
        $style = if ($script:index -ge 2) { $bold } else { $font }
        $height = $event.Graphics.MeasureString($line, $style, $area.Width, $format).Height
        if ($top + $height -gt $area.Bottom -and $top -gt $area.Top) {
            $event.HasMorePages = $true
            return
        }
        $rect = [System.Drawing.RectangleF]::new($area.Left, $top, $area.Width, $height)
        $event.Graphics.DrawString($line, $style, [System.Drawing.Brushes]::Black, $rect, $format)
        $top += $height + 4
        $script:index++
    }
    $event.HasMorePages = $false
})

try {
    while ($true) {
        try {
            $job = Request-Job @{}
            if ($job.id) {
                $state = 'failed'
                try {
                    $script:lines = @($job.lines)
                    $script:index = 0
                    $device.DocumentName = 'Order Desk #' + $job.id
                    if ($job.paper -eq 'A4') {
                        $device.DefaultPageSettings.PaperSize = [System.Drawing.Printing.PaperSize]::new('A4',827,1169)
                    } else {
                        $width = [int]([double]$job.paper * 100 / 25.4)
                        $height = [int](140 + $script:lines.Count * 38)
                        $device.DefaultPageSettings.PaperSize = [System.Drawing.Printing.PaperSize]::new('Receipt',$width,$height)
                    }
                    $device.Print()
                    $state = 'printed'
                } catch {
                    Write-Warning ('Printing failed for job ' + $job.id)
                }
                Request-Job @{id=$job.id; claim=$job.claim; state=$state} | Out-Null
                Write-Host $job.id $state
                continue
            }
        } catch {
            Write-Warning 'Print service unavailable. Check endpoint and branch key.'
            Start-Sleep -Seconds 20
        }
        Start-Sleep -Seconds 5
    }
} finally {
    $device.Dispose()
    $font.Dispose()
    $bold.Dispose()
    $format.Dispose()
}
