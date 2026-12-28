$ErrorActionPreference = 'Stop'
$root = 'D:\liuhecai\backend\runtime\local-public'
$lego = Join-Path $root 'lego\lego.exe'
$path = Join-Path $root 'lego-data'
$webroot = Join-Path $root 'acme-www'
$certDir = Join-Path $path 'certificates'
& $lego --accept-tos --email 'kkjh20260821@outlook.com' --http --http.webroot $webroot --domains 'www.onetjh.shop' --domains 'onetjh.shop' --path $path renew
$leaf = Get-Content (Join-Path $certDir 'www.onetjh.shop.crt') -Raw
$issuer = Get-Content (Join-Path $certDir 'www.onetjh.shop.issuer.crt') -Raw
Set-Content -Path (Join-Path $certDir 'www.onetjh.shop.fullchain.pem') -Value ($leaf.TrimEnd() + "`n" + $issuer.TrimEnd() + "`n")
$nginx = 'D:\liuhecai\backend\runtime\verification-tools\nginx-1.30.8\nginx.exe'
& $nginx -p ($root + '/') -c 'conf/nginx.conf' -s reload
