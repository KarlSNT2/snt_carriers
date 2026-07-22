{*
 * Slot injecté par displayCarrierExtraContent pour les transporteurs type=relay.
 * La carte Leaflet (instance unique) est re-parentée ici à l'ouverture (relay-map.js).
 *}
<div class="snt-relay-slot"
     data-code="{$snt_code|escape:'html':'UTF-8'}"
     data-provider="{$snt_provider|escape:'html':'UTF-8'}"
     data-carrier-id="{$snt_id_carrier|intval}"
     data-postcode="{$snt_postcode|escape:'html':'UTF-8'}"
     data-country="{$snt_country|escape:'html':'UTF-8'}"
     data-address="{$snt_address|escape:'html':'UTF-8'}"
     data-city="{$snt_city|escape:'html':'UTF-8'}">

  <button type="button" class="snt-relay-trigger btn btn-primary">
    {l s='Choisir un point relais' mod='snt_carriers'}
  </button>

  <div class="snt-relay-selected" {if !$snt_selected}hidden{/if}>
    {if $snt_selected}
      <div class="snt-relay-selected-card">
        <strong>{$snt_selected.name|escape:'html':'UTF-8'}</strong><br>
        {$snt_selected.address|escape:'html':'UTF-8'}<br>
        {$snt_selected.zip|escape:'html':'UTF-8'} {$snt_selected.city|escape:'html':'UTF-8'}
        <div><a href="#" class="snt-relay-change">{l s='Changer' mod='snt_carriers'}</a></div>
      </div>
    {/if}
  </div>
</div>
