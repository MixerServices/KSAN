<?php
declare(strict_types=1);
namespace App\Ksan;
final class BalanceDisplay
{
    public static function rows(array $balance,ExchangeRates $rates): array
    {
        $out=[];foreach($balance['values']??[]as $v){
            $unit=$v['unit'];$amount=(float)$v['amount'];
            if($balance['id']==='captcha-rucaptcha'){$out[]=['amount'=>number_format($amount,0,',',' '),'unit'=>'₽','note'=>''];continue;}
            if($balance['id']==='ai'&&$unit==='USD'){
                $usdt=$rates->quote('USD','USDT',abs($amount));$rub=$rates->quote('USD','RUB',abs($amount));$sign=$amount<0?-1:1;
                $out[]=['amount'=>number_format($usdt?$sign*$usdt['value']:$amount,2,',',' '),'unit'=>$usdt?'USDT':'USD','note'=>$usdt?'≈ эквивалент; в Venice '.number_format($amount,2,',',' ').' USD'.($usdt['stale']?' · курс устарел':''):'Курс USDT пока недоступен'];
                if($rub)$out[]=['amount'=>number_format($sign*$rub['value'],2,',',' '),'unit'=>'₽','attributions'=>$rub['attributions'],'note'=>'≈ '.$rub['source'].' · '.$rub['updated'].($rub['stale']?' Курс устарел.':'')];
                else $out[]=['amount'=>'—','unit'=>'₽','note'=>'Курс рубля пока недоступен'];
            }else $out[]=['amount'=>number_format($amount,2,',',' '),'unit'=>$unit==='account_units'?'ед. аккаунта':$unit,'note'=>''];
        }return $out;
    }
}
