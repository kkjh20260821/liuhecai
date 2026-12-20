<?php
namespace app\support;

/** Operator-provisioned release files; no request URL is fetched or redirected. */
final class ClientReleaseService
{
    private const RELEASES = [
        'windows/setup'=>['platform'=>'windows','variant'=>'setup','extensions'=>['exe','msi']],
        'windows/portable'=>['platform'=>'windows','variant'=>'portable','extensions'=>['exe','zip']],
        'android/apk'=>['platform'=>'android','variant'=>'apk','extensions'=>['apk']],
    ];
    public function __construct(private ?string $directory = null) {}
    private function release(string $id): ?array
    {
        if (!isset(self::RELEASES[$id])) return null;
        $root = realpath($this->directory ?? (getenv('CLIENT_RELEASE_DIR') ?: dirname(__DIR__,2).'/storage/client-releases'));
        if ($root === false || !is_dir($root) || !is_file($root.'/manifest.json')) return null;
        $items = json_decode(file_get_contents($root.'/manifest.json'),true,32,JSON_THROW_ON_ERROR);
        $entry = $items[$id] ?? null;
        if (!is_array($entry) || ($entry['enabled'] ?? true) !== true) return null;
        $filename = $entry['file'] ?? '';
        if (!is_string($filename) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,179}$/D',$filename)) return null;
        if (!in_array(strtolower(pathinfo($filename,PATHINFO_EXTENSION)),self::RELEASES[$id]['extensions'],true)) return null;
        $path = realpath($root.'/'.$filename);
        if ($path === false || dirname($path) !== $root || !is_file($path) || !is_readable($path)) return null;
        clearstatcache(true,$path);
        $size=filesize($path);
        if ($size === false || $size === 0) return null;
        $version=$entry['version']??'';
        if (!is_string($version) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_-]{0,39}$/D',$version)) return null;
        $sha512 = $entry['sha512'] ?? null;
        if ($sha512 !== null) {
            // Match the source metadata shape while rejecting unverifiable hashes.
            if (!is_string($sha512)) return null;
            if (preg_match('/^[A-Fa-f0-9]{128}$/D', $sha512)) $decoded=hex2bin($sha512);
            elseif (preg_match('/^[A-Za-z0-9+\/]{86}==$/D', $sha512)) $decoded=base64_decode($sha512,true);
            else return null;
            if ($decoded === false || strlen($decoded) !== 64) return null;
            $actual=hash_file('sha512',$path);
            if($actual===false||!hash_equals($actual,bin2hex($decoded)))return null;
            $sha512=base64_encode($decoded);
        }
        return ['id'=>$id,'platform'=>self::RELEASES[$id]['platform'],'variant'=>self::RELEASES[$id]['variant'],
            'version'=>$version,'filename'=>$filename,'sizeBytes'=>$size,'path'=>$path,'sha512'=>$sha512];
    }
    public function manifest(): array
    {
        $releases=[];
        foreach (self::RELEASES as $id=>$meta) {
            $file=$this->release($id);
            $row=['id'=>$id,'platform'=>$meta['platform'],'variant'=>$meta['variant'],'available'=>$file!==null];
            if ($file) $row+=['version'=>$file['version'],'filename'=>$file['filename'],'sizeBytes'=>$file['sizeBytes'],'url'=>'/api/client-downloads/'.$id];
            $releases[]=$row;
        }
        return ['releases'=>$releases];
    }

    /** Source desktop client metadata endpoint; never invent package hashes. */
    public function windowsManifest(): ?array
    {
        $setup=$this->release('windows/setup');$portable=$this->release('windows/portable');
        if(!$setup&&!$portable)return null;
        $version=$setup['version']??$portable['version'];
        $row=static function(?array $file): ?array {
            if(!$file)return null;
            $row=['name'=>$file['filename'],'size'=>$file['sizeBytes'],'version'=>$file['version']];
            if (is_string($file['sha512'] ?? null)) $row['sha512']=$file['sha512'];
            return $row;
        };
        $host=parse_url((string)(getenv('APP_ORIGIN')?:''),PHP_URL_HOST);
        return ['hostname'=>is_string($host)&&$host!==''?$host:'localhost','version'=>$version,
            'setup'=>$row($setup),'portable'=>$row($portable)];
    }
    public function download(string $id): ?\support\Response
    {
        $file=$this->release($id);
        if (!$file) return null;
        return (new \support\Response())->download($file['path'],$file['filename'])->withHeaders([
            'Content-Type'=>'application/octet-stream','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
        ]);
    }
}
