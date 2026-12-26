<?php
declare(strict_types=1);
namespace App\Ksan;
/** Non-destructive repair: keep originals, visibility and operator-selected sources. */
final class MediaMaintenance
{
    public function __construct(private Db $db,private string $root,private string $boundary){}
    public function run(bool $permissions=false): array
    {
        $report=['root'=>$this->root,'checked'=>0,'readable'=>0,'missing'=>0,'unreadable'=>0,'disabled'=>0,'linked'=>0,'permission_failures'=>[],'examples'=>[],'watermark_gd'=>Watermark::available()];
        if(!is_dir($this->root))@mkdir($this->root,0775,true);
        $path=rtrim($this->root,'/');$boundary=rtrim($this->boundary,'/');
        if($permissions){
            // Only the application's data subtree. Never chmod /media, /home or the whole project.
            if(str_starts_with($path,$boundary.'/')){
                $parts=explode('/',substr($path,strlen($boundary)+1));$walk=$boundary;
                foreach($parts as $part){$walk.='/'.$part;if(is_link($walk))throw new \RuntimeException('MEDIA_SYMLINK');
                    if(is_dir($walk)){ $mode=(fileperms($walk)&07777)|0071; if(!@chmod($walk,$mode))$report['permission_failures'][]=$walk; }
                }
            }
            if(is_link($path))throw new \RuntimeException('MEDIA_SYMLINK');
            if(is_dir($path)&&!@chmod($path,(fileperms($path)&07777)|0075))$report['permission_failures'][]=$path;
        }
        $last=0;$media=new Media($this->db,$this->root);
        do{
            $rows=$this->db->all('SELECT * FROM media_assets WHERE id>? ORDER BY id LIMIT 400',[$last]);
            foreach($rows as $row){
                $last=(int)$row['id'];$report['checked']++;$uid=$row['uid'];$file=$path.'/'.$uid;
                if(!Media::validUid($uid)||is_link($file)){if(count($report['examples'])<20)$report['examples'][]=['uid'=>$uid,'reason'=>'invalid_or_symlink'];continue;}
                if($row['deleted_at']!==null||!(int)$row['enabled']){$report['disabled']++;continue;}
                if($permissions&&is_file($file)&&!@chmod($file,(fileperms($file)&0777)|0064))$report['permission_failures'][]=$file;
                clearstatcache(true,$file);
                if(!file_exists($file)){$report['missing']++;$reason='missing_or_parent_inaccessible';}
                elseif(!$media->file($uid)){$report['unreadable']++;$reason='unreadable_or_invalid';}
                else{$report['readable']++;continue;}
                if(count($report['examples'])<20)$report['examples'][]=['uid'=>$uid,'reason'=>$reason];
            }
        }while(count($rows)===400);
        // Only repair NULL automatically chosen sources. Do not touch manual overrides or flags.
        $lastSeller=0;do{
        $profiles=$this->db->all('SELECT id FROM sellers WHERE id>? AND photo_card_id IS NULL AND photo_uid_override IS NULL AND is_edit_locked=0 AND photo_enabled=1 ORDER BY id LIMIT 200',[$lastSeller]);
        foreach($profiles as $s){$lastSeller=(int)$s['id'];
            foreach($this->db->all('SELECT c.id,f.photo_uid FROM seller_cards c JOIN photos f ON f.card_id=c.id AND f.position=0 JOIN platforms p ON p.id=c.platform_id WHERE c.seller_id=? AND c.is_edit_locked=0 AND p.is_edit_locked=0 AND f.enabled=1 ORDER BY c.id',[$s['id']]) as $c){
                if(!$media->file($c['photo_uid']))continue;
                $report['linked']+=$this->db->run('UPDATE sellers SET photo_card_id=? WHERE id=? AND photo_card_id IS NULL AND photo_uid_override IS NULL AND is_edit_locked=0',[$c['id'],$s['id']]);break;
            }
        }
        }while(count($profiles)===200);
        $report['permission_failures']=array_values(array_unique($report['permission_failures']));
        return $report;
    }
}
