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
$font = New-Object System.Drawing.Font('Arial', 10)
$bold = New-Object System.Drawing.Font('Arial', 12, [System.Drawing.FontStyle]::Bold)
$heading = New-Object System.Drawing.Font('Arial', 16, [System.Drawing.FontStyle]::Bold)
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
        $style = if ($line -match ' #\S+$') { $heading } elseif ($line -match '^(\d+ x |READY BY|NOTE|REPRINT)') { $bold } else { $font }
        $format.Alignment = if ($style -eq $heading -or $script:index -eq 0) { 'Center' } else { 'Near' }
        if ($line -match '^-+$') {
            $event.Graphics.DrawLine([System.Drawing.Pens]::Black,$area.Left,$top+3,$area.Right,$top+3)
            $top += 8
            $script:index++
            continue
        }
        $height = $event.Graphics.MeasureString($line, $style, $area.Width, $format).Height
        if ($top + $height -gt $area.Bottom -and $top -gt $area.Top) {
            $event.HasMorePages = $true
            return
        }
        $rect = [System.Drawing.RectangleF]::new($area.Left, $top, $area.Width, $height)
        $event.Graphics.DrawString($line, $style, [System.Drawing.Brushes]::Black, $rect, $format)
        $top += $height + $script:spacing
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
                    $points = if ($job.template.size) { [int]$job.template.size } else { 11 }
                    $margin = if ($job.template.margin) { [int]($job.template.margin * 100 / 25.4) } else { 12 }
                    $script:spacing = switch ($job.template.spacing) { 'compact' {2} 'roomy' {8} default {4} }
                    $font.Dispose()
                    $bold.Dispose()
                    $heading.Dispose()
                    $font = [System.Drawing.Font]::new('Arial', $points)
                    $bold = [System.Drawing.Font]::new('Arial', ($points+1), [System.Drawing.FontStyle]::Bold)
                    $heading = [System.Drawing.Font]::new('Arial', ($points+5), [System.Drawing.FontStyle]::Bold)
                    $device.DefaultPageSettings.Margins = [System.Drawing.Printing.Margins]::new($margin,$margin,$margin,$margin)
                    $device.DocumentName = 'Order Desk #' + $job.id
                    if ($job.paper -eq 'A4') {
                        $device.DefaultPageSettings.PaperSize = [System.Drawing.Printing.PaperSize]::new('A4',827,1169)
                    } else {
                        $width = [int]([double]$job.paper * 100 / 25.4)
                        $height = [int](140 + $script:lines.Count * ($points*2 + $script:spacing + 10))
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
    $heading.Dispose()
    $format.Dispose()
}
