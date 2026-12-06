# AURORA CINEMA - Build & Dong goi phien ban up len Shared Hosting (cPanel)
$ErrorActionPreference = "Stop"
$root = $PSScriptRoot
$deployDir = Join-Path $root "deploy_cpanel"
$zipPath = Join-Path $root "deploy_cpanel.zip"

Write-Host "========================================================" -ForegroundColor Cyan
Write-Host "   AURORA CINEMA - BUILD & DONG GOI SHARED HOSTING      " -ForegroundColor Yellow
Write-Host "========================================================" -ForegroundColor Cyan

# 1. Build 4 Frontend (Production mode: same-origin paths + /pos/, /tms/, /ems/)
$frontends = @(
    @{ Name = "Customer Web (/)"; Dir = "customer\frontend" },
    @{ Name = "POS System (/pos/)"; Dir = "pos\frontend" },
    @{ Name = "TMS System (/tms/)"; Dir = "tms\frontend" },
    @{ Name = "EMS System (/ems/)"; Dir = "ems\frontend" }
)

foreach ($fe in $frontends) {
    Write-Host "[Build] Dang build $($fe.Name)..." -ForegroundColor Green
    $fePath = Join-Path $root $fe.Dir
    Push-Location $fePath
    try {
        & "$fePath\node_modules\.bin\vite.cmd" build
        if ($LASTEXITCODE -ne 0) {
            throw "Build that bai tai $($fe.Dir)"
        }
    } finally {
        Pop-Location
    }
}

# 2. Don dep thu muc deploy_cpanel cu
if (Test-Path $deployDir) {
    Remove-Item -Path $deployDir -Recurse -Force
}
if (Test-Path $zipPath) {
    Remove-Item -Path $zipPath -Force
}
New-Item -ItemType Directory -Path $deployDir | Out-Null

function Copy-FolderSafe($src, $dst, $excludeDirs = @("node_modules", ".git", ".chunks")) {
    New-Item -ItemType Directory -Path $dst -Force | Out-Null
    $args = @($src, $dst, "/E", "/NFL", "/NDL", "/NJH", "/NJS", "/NC", "/NS")
    if ($excludeDirs.Count -gt 0) {
        $args += "/XD"
        $args += $excludeDirs
    }
    & robocopy @args | Out-Null
    if ($LASTEXITCODE -ge 8) {
        throw "Robocopy loi ($LASTEXITCODE) khi copy $src -> $dst"
    }
}

# 3. Copy 4 Frontend dist/
Write-Host "[Pack] Dang gom 4 Frontend vao deploy_cpanel/..." -ForegroundColor Cyan
Copy-FolderSafe (Join-Path $root "customer\frontend\dist") $deployDir @()
Copy-FolderSafe (Join-Path $root "pos\frontend\dist") (Join-Path $deployDir "pos") @()
Copy-FolderSafe (Join-Path $root "tms\frontend\dist") (Join-Path $deployDir "tms") @()
Copy-FolderSafe (Join-Path $root "ems\frontend\dist") (Join-Path $deployDir "ems") @()

# 4. Copy 4 Backend PHP (giu nguyen uploads/, app/, config/, public/, .htaccess)
Write-Host "[Pack] Dang gom 4 Backend PHP vao deploy_cpanel/..." -ForegroundColor Cyan
Copy-FolderSafe (Join-Path $root "customer\backend") (Join-Path $deployDir "customer\backend") @(".git", "vendor", "node_modules")
Copy-FolderSafe (Join-Path $root "pos\backend") (Join-Path $deployDir "pos\backend") @(".git", "vendor", "node_modules")
Copy-FolderSafe (Join-Path $root "tms\backend") (Join-Path $deployDir "tms\backend") @(".git", "vendor", "node_modules", ".chunks")
Copy-FolderSafe (Join-Path $root "ems\backend") (Join-Path $deployDir "ems\backend") @(".git", "vendor", "node_modules")

# 5. Chi dong goi file mau; khong tao hosting-config.php trong ZIP cap nhat de tranh ghi de thong tin DB that tren cPanel.
Copy-Item (Join-Path $root "hosting-config.example.php") (Join-Path $deployDir "hosting-config.example.php") -Force

# 6. Tao file .htaccess goc cho public_html/
$rootHtaccess = @'
Options -Indexes

<FilesMatch "^(hosting-config(\.example)?\.php|\.env(\..*)?|.*\.sql)$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order allow,deny
        Deny from all
    </IfModule>
</FilesMatch>

<IfModule mod_rewrite.c>
    RewriteEngine On

    # Cho phep AutoSSL / Let's Encrypt xac thuc tu dong
    RewriteRule ^\.well-known/ - [L]

    # Chan truy cap truc tiep file .env trong moi thu muc con
    RewriteRule (^|/)\.env - [F,L]

    # Phuc vu truc tiep file/thu muc that va cac backend API
    RewriteCond %{REQUEST_FILENAME} -f [OR]
    RewriteCond %{REQUEST_FILENAME} -d
    RewriteRule ^ - [L]

    RewriteRule ^(customer|pos|tms|ems)/backend/ - [L]

    # SPA fallback cho tung phan he con
    RewriteRule ^pos(/.*)?$ /pos/index.html [L]
    RewriteRule ^tms(/.*)?$ /tms/index.html [L]
    RewriteRule ^ems(/.*)?$ /ems/index.html [L]

    # SPA fallback cho Customer Portal o root
    RewriteRule ^ /index.html [L]
</IfModule>
'@
[System.IO.File]::WriteAllText((Join-Path $deployDir ".htaccess"), $rootHtaccess, [System.Text.UTF8Encoding]::new($false))

# 7. Nen thanh deploy_cpanel.zip voi duong dan chuan POSIX '/' (bao gom ca .htaccess & .env)
Write-Host "[Zip] Dang nen deploy_cpanel.zip..." -ForegroundColor Cyan
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
$zip = [System.IO.Compression.ZipFile]::Open($zipPath, [System.IO.Compression.ZipArchiveMode]::Create)
try {
    $baseLen = $deployDir.TrimEnd('\', '/').Length + 1
    Get-ChildItem -Path $deployDir -Recurse -Force -File | ForEach-Object {
        $rel = $_.FullName.Substring($baseLen).Replace('\', '/')
        [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $_.FullName, $rel, [System.IO.Compression.CompressionLevel]::Optimal) | Out-Null
    }
} finally {
    $zip.Dispose()
}

$zipMb = [Math]::Round((Get-Item $zipPath).Length / 1MB, 2)
Write-Host ""
Write-Host "HOAN TAT DONG GOI CPANEL!" -ForegroundColor Green
Write-Host " - Thu muc : $deployDir" -ForegroundColor White
Write-Host " - File Zip: $zipPath ($zipMb MB)" -ForegroundColor White

