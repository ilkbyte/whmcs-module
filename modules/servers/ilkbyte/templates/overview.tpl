{* Tüm değişken çıktıları escape edilir. *}
<div class="ilkbyte text-left">
{if $state eq 'inactive'}
    <div class="alert alert-warning">Hizmet aktif olmadığı için sunucu yönetimi kapalı.</div>
{elseif $state eq 'pending'}
    <div class="alert alert-info">Sunucunuz henüz hazır değil.</div>
{elseif $state eq 'error'}
    <div class="alert alert-danger">Sunucu bilgileri şu anda alınamıyor. Kurulum yeni başladıysa birkaç dakika sonra yenileyin.</div>
{else}
    {if $flash}<div class="alert alert-{if $flash.ok}success{else}danger{/if}">{$flash.text|escape}</div>{/if}
    {if $error}<div class="alert alert-warning">{$error|escape}</div>{/if}

    {capture assign="hidden"}<input type="hidden" name="token" value="{$token}"><input type="hidden" name="ilk_csrf" value="{$csrf|escape}">{/capture}
    {assign var="url" value="clientarea.php?action=productdetails&amp;id=`$serviceid`"}

    <h4>{$name|escape} <span class="label label-{if $status eq 'running'}success{else}default{/if} badge badge-{if $status eq 'running'}success{else}secondary{/if}">{if $status eq 'running'}Çalışıyor{else}{$status|default:'Bilinmiyor'|escape}{/if}</span></h4>

    <form method="post" action="{$url}">
        {$hidden}<input type="hidden" name="ilk_action" value="power">
        <button class="btn btn-success" name="set" value="start">Başlat</button>
        <button class="btn btn-default btn-secondary" name="set" value="reboot" onclick="return confirm('Sunucu yeniden başlatılsın mı?')">Yeniden başlat</button>
        <button class="btn btn-warning" name="set" value="shutdown" onclick="return confirm('Sunucu kapatılsın mı?')">Kapat</button>
        <button class="btn btn-danger" name="set" value="destroy" onclick="return confirm('Zorla kapatmak veri kaybına yol açabilir. Devam edilsin mi?')">Zorla kapat</button>
    </form>

    <p style="margin-top:15px">Trafik: {$used_gb} GB / {$limit_gb} GB (%{$percent})</p>
    <div class="progress"><div class="progress-bar" style="width:{$percent}%"></div></div>
    {if $private_ip}<p>Özel IP: {$private_ip|escape}</p>{/if}

    <h5>IP adresleri ve rDNS</h5>
    {foreach $ips as $ip}
        <form method="post" action="{$url}" class="form-inline" style="margin-bottom:6px">
            {$hidden}<input type="hidden" name="ilk_action" value="rdns"><input type="hidden" name="ip" value="{$ip.address|escape}">
            <code>{$ip.address|escape}</code>
            <input type="text" class="form-control" name="rdns" value="{$ip.rdns|default:''|escape}" placeholder="rDNS" aria-label="rDNS {$ip.address|escape}">
            <button class="btn btn-default btn-secondary">Kaydet</button>
        </form>
    {foreachelse}
        <p>IP adresi henüz atanmadı.</p>
    {/foreach}

    {if $snapshots_enabled}
        <h5>Snapshot</h5>
        {foreach $snapshots as $snap}
            <form method="post" action="{$url}" class="form-inline" style="margin-bottom:6px">
                {$hidden}<input type="hidden" name="snapshot" value="{$snap.name|escape}">
                <strong>{$snap.name|escape}</strong> <small>{$snap.date|default:''|escape}</small>
                <label><input type="checkbox" name="confirm" value="1"> Mevcut verilerin üzerine yazılsın</label>
                <button class="btn btn-warning" name="ilk_action" value="snapshot_revert">Geri dön</button>
                <button class="btn btn-danger" name="ilk_action" value="snapshot_delete" onclick="return confirm('Snapshot silinsin mi?')">Sil</button>
            </form>
        {/foreach}
        <form method="post" action="{$url}" class="form-inline">
            {$hidden}<input type="hidden" name="ilk_action" value="snapshot_create">
            <input type="text" class="form-control" name="snapshot" pattern="[A-Za-z0-9]{literal}{1,32}{/literal}" placeholder="Snapshot adı" aria-label="Snapshot adı" required>
            <button class="btn btn-primary">Snapshot al</button>
        </form>
    {/if}

    <h5>Kurtarma</h5>
    <form method="post" action="{$url}" class="form-inline">
        {$hidden}
        <input type="password" class="form-control" name="password" minlength="8" placeholder="Yeni parola" aria-label="Yeni parola" autocomplete="new-password">
        <input type="password" class="form-control" name="repassword" minlength="8" placeholder="Parola tekrar" aria-label="Parola tekrar" autocomplete="new-password">
        <button class="btn btn-default btn-secondary" name="ilk_action" value="rescue">Kurtarma modunu aç</button>
        <button class="btn btn-default btn-secondary" name="ilk_action" value="rescue_password" onclick="return confirm('Root parolası sıfırlansın mı?')">Root parolasını sıfırla</button>
        <button class="btn btn-default btn-secondary" name="ilk_action" value="rescue_exit">Kurtarma modundan çık</button>
    </form>
{/if}
</div>
