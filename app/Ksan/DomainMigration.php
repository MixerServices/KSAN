<?php
declare(strict_types=1);
namespace App\Ksan;

/** Однократное разделение старых приватных URL. Публичность никогда не включается автоматически. */
final class DomainMigration
{
    public static function run(Db $db): void
    {
        foreach($db->all('SELECT * FROM parser_platform_settings ORDER BY platform_id')as $settings){
            $id=(int)$settings['platform_id'];$values=json_decode($settings['collection_json'],true,16,JSON_THROW_ON_ERROR);
            if(!is_array($values))throw new \RuntimeException('DOMAIN_MIGRATION_CONFIG');
            if(empty($values['login_url'])){
                $old=$db->one("SELECT url FROM platform_endpoints WHERE platform_id=? AND visibility='parser' AND parser_role IN ('login','entry') ORDER BY CASE parser_role WHEN 'login' THEN 0 ELSE 1 END,priority DESC,id LIMIT 1",[$id]);
                if($old)$values['login_url']=$old['url'];
            }
            foreach(['login_url','cities_url','categories_url','sellers_url','products_url']as $key){
                $value=$values[$key]??'';if($value==='')continue;
                $origin=DomainUrls::origin($value);$path=DomainUrls::legacyPath($value);
                if($path===null)throw new \RuntimeException('DOMAIN_MIGRATION_PATH: platform #'.$id.' / '.$key);
                if($origin!==null)self::ensure($db,$id,$origin);
                $values[$key]=$path;
            }
            $db->run('UPDATE parser_platform_settings SET collection_json=? WHERE platform_id=?',[Text::json($values),$id]);
        }
        // Публичные origin канонизируются для общего статуса зеркала; пути, query и фрагменты остаются как были.
        foreach($db->all("SELECT id,url FROM platform_endpoints WHERE visibility='public'")as $row){
            $origin=DomainUrls::canonicalUrl($row['url']);
            if($origin!==null&&$origin!==$row['url'])$db->run('UPDATE platform_endpoints SET url=? WHERE id=?',[$origin,$row['id']]);
        }
        foreach($db->all("SELECT id,url FROM platform_endpoints WHERE visibility='parser'")as $row){
            $origin=DomainUrls::origin($row['url']);
            if($origin===null)throw new \RuntimeException('DOMAIN_MIGRATION_URL: endpoint #'.$row['id']);
            $db->run('UPDATE platform_endpoints SET url=?,parser_enabled=1 WHERE id=?',[$origin,$row['id']]);
        }
    }
    private static function ensure(Db $db,int $platform,string $origin): void
    {
        // Уже существующие приватные записи сохраняют ID, включая привязки CAPTCHA.
        foreach($db->all("SELECT id,url FROM platform_endpoints WHERE platform_id=? AND (visibility='parser' OR parser_enabled=1)",[$platform])as $row)
            if(DomainUrls::origin($row['url'])===$origin)return;
        $db->insert('platform_endpoints',['platform_id'=>$platform,'url'=>$origin,'label'=>'Домен сканера (перенесён при обновлении)',
            'visibility'=>'parser','parser_enabled'=>1,'parser_role'=>'entry','status'=>'pending','build_seller'=>0,'build_offer'=>0,'show_platform'=>0,
            'created_at'=>gmdate('Y-m-d H:i:s')]);
    }
}
