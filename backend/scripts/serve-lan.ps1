# Jalankan backend ULP Sribhawono untuk akses LAN (HP lapangan) di port 8000.
#
# Mengapa tidak `php artisan serve`: ServeCommand hanya meneruskan env var tertentu
# (APP_ENV, PATH, SYSTEMROOT, ...) ke server anak. TEMP/TMP ikut terbuang, sehingga PHP
# di Windows tidak bisa membuat file sementara dan SEMUA unggah foto (multipart) gagal 422
# "failed to upload". Skrip ini menjalankan server bawaan PHP yang sama (router Laravel
# server.php, docroot public/) dengan upload_tmp_dir dan sys_temp_dir eksplisit.
#
# Batas unggah PHP bawaan (2 MB/foto, 8 MB/kirim) lebih kecil dari aturan aplikasi
# (MediaStore::MAX_KILOBYTES = 10 MB/foto). Skrip ini menyamakan batas per foto dengan aturan
# aplikasi. Aplikasi tetap wajib mengompres foto (docs/MOBILE_API_GUIDE.md §9).
# Hasil pemeriksaan tampil di Dashboard Admin -> "Kesiapan konfigurasi" (item Server: ...).
#
# display_errors=0: tanpa ini, request di atas post_max_size membuat PHP mencetak warning HTML
# sebelum Laravel berjalan; header terlanjur terkirim sehingga klien menerima HTTP 200 berisi HTML,
# bukan 413 dari ValidatePostSize. Warning PHP tetap dicatat (log_errors=1) ke
# storage/logs/php-lan-errors.log, bukan dikirim ke klien.
#
# Pemakaian (PowerShell, dari folder mana pun):
#   powershell -ExecutionPolicy Bypass -File backend\scripts\serve-lan.ps1
#   powershell -ExecutionPolicy Bypass -File backend\scripts\serve-lan.ps1 -Port 8000 -BindHost 0.0.0.0
#
# Tidak mengubah .env, database, firewall, atau kredensial. Server menolak berjalan bila port
# sudah dipakai (hanya satu instance). Log akses (termasuk IP klien) tampil di konsol ini.
param(
    [int] $Port = 8000,
    [string] $BindHost = '0.0.0.0',
    [string] $Php = (Join-Path $env:USERPROFILE '.config\herd\bin\php84\php.exe')
)

$ErrorActionPreference = 'Stop'
$backend = Split-Path -Parent $PSScriptRoot
$public = Join-Path $backend 'public'
$router = Join-Path $backend 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'

if (-not (Test-Path $Php)) { throw "PHP tidak ditemukan: $Php" }
if (-not (Test-Path $router)) { throw "Router Laravel tidak ditemukan (jalankan composer install): $router" }

$listening = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
if ($listening) {
    $owners = ($listening | Select-Object -ExpandProperty OwningProcess -Unique) -join ', '
    throw "Port $Port sudah dipakai (PID $owners). Hentikan instance lama dulu; hanya satu server boleh aktif."
}

$tmp = if ($env:TEMP) { $env:TEMP } else { Join-Path $env:USERPROFILE 'AppData\Local\Temp' }
if (-not (Test-Path $tmp)) { throw "Folder temp tidak ada: $tmp" }

# APP_ENV dari shell akan menimpa .env (mis. sisa sesi gladi); kosongkan agar .env utama berlaku.
Remove-Item Env:APP_ENV -ErrorAction SilentlyContinue

$phpLog = Join-Path $backend 'storage\logs\php-lan-errors.log'

Write-Host "ULP Sribhawono backend LAN -> http://${BindHost}:$Port  (upload tmp: $tmp)"
Write-Host 'Hentikan dengan Ctrl+C.'
Set-Location $public
& $Php -d "upload_tmp_dir=$tmp" -d "sys_temp_dir=$tmp" `
    -d upload_max_filesize=10M -d post_max_size=32M -d max_file_uploads=30 `
    -d display_errors=0 -d display_startup_errors=0 -d log_errors=1 -d "error_log=$phpLog" `
    -S "${BindHost}:$Port" $router
