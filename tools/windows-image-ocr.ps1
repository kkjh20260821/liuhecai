param(
  [string]$ImagePath,
  [string]$Language = 'zh-Hans-CN',
  [switch]$Capabilities,
  [switch]$Words
)
$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false)
Add-Type -AssemblyName System.Runtime.WindowsRuntime
[Windows.Media.Ocr.OcrEngine, Windows.Foundation, ContentType=WindowsRuntime] | Out-Null
if ($Capabilities) {
  @{ engine='windows'; languages=@([Windows.Media.Ocr.OcrEngine]::AvailableRecognizerLanguages | ForEach-Object {$_.LanguageTag}); maxImageDimension=[Windows.Media.Ocr.OcrEngine]::MaxImageDimension } | ConvertTo-Json -Compress
  exit 0
}
if ([string]::IsNullOrWhiteSpace($ImagePath) -or -not [IO.Path]::IsPathRooted($ImagePath) -or -not [IO.File]::Exists($ImagePath)) { throw 'Invalid OCR image path' }
$ImagePath = [IO.Path]::GetFullPath($ImagePath)
$asTask = [System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object { $_.Name -eq 'AsTask' -and $_.IsGenericMethod -and $_.GetGenericArguments().Count -eq 1 -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1' } | Select-Object -First 1
function Await-WinRt($Operation, [Type]$ResultType) {
  $task = $asTask.MakeGenericMethod($ResultType).Invoke($null, @($Operation))
  if (-not $task.Wait(20000)) { throw 'OCR operation timeout' }
  return $task.Result
}
[Windows.Storage.StorageFile, Windows.Storage, ContentType=WindowsRuntime] | Out-Null
[Windows.Storage.Streams.IRandomAccessStream, Windows.Storage.Streams, ContentType=WindowsRuntime] | Out-Null
[Windows.Graphics.Imaging.BitmapDecoder, Windows.Graphics.Imaging, ContentType=WindowsRuntime] | Out-Null
[Windows.Graphics.Imaging.SoftwareBitmap, Windows.Graphics.Imaging, ContentType=WindowsRuntime] | Out-Null
[Windows.Globalization.Language, Windows.Globalization, ContentType=WindowsRuntime] | Out-Null
$stream = $null; $bitmap = $null
try {
  $file = Await-WinRt ([Windows.Storage.StorageFile]::GetFileFromPathAsync($ImagePath)) ([Windows.Storage.StorageFile])
  $stream = Await-WinRt ($file.OpenAsync([Windows.Storage.FileAccessMode]::Read)) ([Windows.Storage.Streams.IRandomAccessStream])
  $decoder = Await-WinRt ([Windows.Graphics.Imaging.BitmapDecoder]::CreateAsync($stream)) ([Windows.Graphics.Imaging.BitmapDecoder])
  if ([double]$decoder.PixelWidth * $decoder.PixelHeight -gt 40000000) { throw 'OCR image exceeds pixel limit' }
  $max = [Windows.Media.Ocr.OcrEngine]::MaxImageDimension
  $scale = [Math]::Min(1.0, $max / [Math]::Max($decoder.PixelWidth, $decoder.PixelHeight))
  $transform = New-Object Windows.Graphics.Imaging.BitmapTransform
  $transform.ScaledWidth = [uint32][Math]::Max(1, [Math]::Floor($decoder.PixelWidth * $scale))
  $transform.ScaledHeight = [uint32][Math]::Max(1, [Math]::Floor($decoder.PixelHeight * $scale))
  $bitmap = Await-WinRt ($decoder.GetSoftwareBitmapAsync([Windows.Graphics.Imaging.BitmapPixelFormat]::Bgra8, [Windows.Graphics.Imaging.BitmapAlphaMode]::Premultiplied, $transform, [Windows.Graphics.Imaging.ExifOrientationMode]::RespectExifOrientation, [Windows.Graphics.Imaging.ColorManagementMode]::DoNotColorManage)) ([Windows.Graphics.Imaging.SoftwareBitmap])
  $engine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromLanguage((New-Object Windows.Globalization.Language($Language)))
  if ($null -eq $engine) { throw 'OCR language is not installed' }
  $result = Await-WinRt ($engine.RecognizeAsync($bitmap)) ([Windows.Media.Ocr.OcrResult])
  $lines = @($result.Lines | ForEach-Object {$_.Text})
  # WinRT inserts spaces between Chinese characters and can split a printed
  # multi-digit amount. Rejoin only geometrically adjacent words on one line;
  # preserve the wider gaps that separate independent numbers and fields.
  $joinedLines = @($result.Lines | ForEach-Object {
    $joined='';$previous=$null
    foreach($word in $_.Words){
      if($null -ne $previous){
        $height=[Math]::Max($previous.BoundingRect.Height,$word.BoundingRect.Height)
        $gap=$word.BoundingRect.X-$previous.BoundingRect.X-$previous.BoundingRect.Width
        $sameScript=(($previous.Text -match '^[\u3400-\u9fff]+$') -and ($word.Text -match '^[\u3400-\u9fff]+$')) -or
          (($previous.Text -match '^[0-9.,]+$') -and ($word.Text -match '^[0-9.,]+$')) -or
          (($previous.Text -match '^[A-Za-z]+$') -and ($word.Text -match '^[A-Za-z]+$'))
        if(-not $sameScript -or $gap -gt $height*0.35 -or [Math]::Abs($word.BoundingRect.Y-$previous.BoundingRect.Y) -gt $height*0.5){$joined+=' '}
      }
      $joined+=$word.Text;$previous=$word
    }
    $joined
  })
  $output=@{ engine='windows'; language=$Language; text=($joinedLines -join "`n"); rawText=($lines -join "`n"); width=$transform.ScaledWidth; height=$transform.ScaledHeight }
  if($Words){$output.lines=@($result.Lines|ForEach-Object{@{text=$_.Text;words=@($_.Words|ForEach-Object{@{text=$_.Text;x=$_.BoundingRect.X;y=$_.BoundingRect.Y;width=$_.BoundingRect.Width;height=$_.BoundingRect.Height}})}})}
  $output | ConvertTo-Json -Compress -Depth 8
} finally {
  if ($null -ne $bitmap) { $bitmap.Dispose() }
  if ($null -ne $stream) { $stream.Dispose() }
}
