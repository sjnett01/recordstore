param(
    [Parameter(Mandatory)][string]$FfmpegBuildDirectory,
    [string]$OutputZip,
    [string]$StagingRoot = [IO.Path]::GetTempPath(),
    [string]$RepositoryRoot = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
)
$ErrorActionPreference = 'Stop'
$version = '8.1.1'
$archive = Join-Path $FfmpegBuildDirectory "ffmpeg-$version.tar.xz"
$source = Join-Path $FfmpegBuildDirectory "ffmpeg-$version"
if ((Get-FileHash -LiteralPath $archive).Hash -ne 'b6863adde98898f42602017462871b5f6333e65aec803fdd7a6308639c52edf3') {
    throw 'Unexpected FFmpeg source archive checksum.'
}
if (-not $OutputZip) {
    $OutputZip = Join-Path $RepositoryRoot 'public/assets/downloads/recordstore-preview-maker-windows-x64.zip'
}
$stage = Join-Path $StagingRoot ('recordstore-portable-' + [guid]::NewGuid().ToString('N'))
$bin = Join-Path $stage 'bin'
$effects = Join-Path $stage 'effects'
$sources = Join-Path $stage 'source'
New-Item -ItemType Directory -Path $stage,$bin,$effects,$sources | Out-Null
try {
    $compiler = Join-Path $env:SystemRoot 'Microsoft.NET/Framework64/v4.0.30319/csc.exe'
    $app = Join-Path $stage 'RecordStore Preview Maker.exe'
    & $compiler /nologo /target:winexe /platform:x64 /codepage:65001 "/out:$app" /r:System.Windows.Forms.dll /r:System.Drawing.dll (Join-Path $PSScriptRoot 'PreviewMaker.cs')
    if ($LASTEXITCODE -ne 0) { throw 'The Windows Preview Maker failed to compile.' }
    foreach ($file in 'ffmpeg.exe','ffprobe.exe') { Copy-Item -LiteralPath (Join-Path $source $file) -Destination $bin }
    foreach ($file in 'classic-backspin.wav','transformer-stutter.wav','montage-whoosh-scratch.wav','vinyl-brake.wav') {
        Copy-Item -LiteralPath (Join-Path $RepositoryRoot "private/assets/montage/$file") -Destination $effects
    }
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'README.txt') -Destination $stage
    Copy-Item -LiteralPath $archive,(Join-Path $source 'COPYING.LGPLv2.1'),(Join-Path $PSScriptRoot 'build-ffmpeg.sh') -Destination $sources
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $OutputZip) | Out-Null
    Compress-Archive -Path (Join-Path $stage '*') -DestinationPath $OutputZip -Force
}
finally {
    # Only remove the unique, explicitly created package staging directory.
    Remove-Item -LiteralPath $stage -Recurse -Force
}
