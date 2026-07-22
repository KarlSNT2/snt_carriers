{*
 * Page BO — activation/désactivation des transporteurs SNT (MVP : domicile).
 *}
<div class="panel">
  <div class="panel-heading">
    <i class="icon-truck"></i> {l s='Transporteurs SNT — activation' mod='snt_carriers'}
  </div>

  <p class="text-muted">
    {l s='Les frais de port sont gérés par Advanced Shipping Cost (ASC). Ce module ne fait que provisionner les transporteurs et gérer leur affichage au front.' mod='snt_carriers'}
  </p>

  <form method="post" action="{$snt_form_action|escape:'html':'UTF-8'}">
    <table class="table">
      <thead>
        <tr>
          <th>{l s='Transporteur' mod='snt_carriers'}</th>
          <th>{l s='Code' mod='snt_carriers'}</th>
          <th>{l s='Type' mod='snt_carriers'}</th>
          <th>{l s='Zones' mod='snt_carriers'}</th>
          <th>{l s='Délai' mod='snt_carriers'}</th>
          <th class="text-center">{l s='id_carrier' mod='snt_carriers'}</th>
          <th class="text-center">{l s='id_reference' mod='snt_carriers'}</th>
          <th class="text-center">{l s='Actif' mod='snt_carriers'}</th>
        </tr>
      </thead>
      <tbody>
        {foreach from=$snt_rows item=row}
          <tr>
            <td><strong>{$row.name|escape:'html':'UTF-8'}</strong></td>
            <td><code>{$row.code|escape:'html':'UTF-8'}</code></td>
            <td>{$row.type|escape:'html':'UTF-8'}</td>
            <td>{$row.zones|escape:'html':'UTF-8'}</td>
            <td>{$row.delay|escape:'html':'UTF-8'}</td>
            <td class="text-center">{$row.id_carrier|intval}</td>
            <td class="text-center">{$row.id_reference|intval}</td>
            <td class="text-center">
              {if $row.provisioned}
                <span class="switch prestashop-switch fixed-width-lg">
                  <input type="radio" name="active_{$row.code|escape:'html':'UTF-8'}" id="active_{$row.code|escape:'html':'UTF-8'}_on" value="1" {if $row.active}checked="checked"{/if}>
                  <label for="active_{$row.code|escape:'html':'UTF-8'}_on">{l s='Oui' mod='snt_carriers'}</label>
                  <input type="radio" name="active_{$row.code|escape:'html':'UTF-8'}" id="active_{$row.code|escape:'html':'UTF-8'}_off" value="0" {if !$row.active}checked="checked"{/if}>
                  <label for="active_{$row.code|escape:'html':'UTF-8'}_off">{l s='Non' mod='snt_carriers'}</label>
                  <a class="slide-button btn"></a>
                </span>
              {else}
                <span class="label label-warning">{l s='Non provisionné' mod='snt_carriers'}</span>
              {/if}
            </td>
          </tr>
        {foreachelse}
          <tr><td colspan="8">{l s='Aucun transporteur provisionné.' mod='snt_carriers'}</td></tr>
        {/foreach}
      </tbody>
    </table>

    <div class="panel-footer">
      <button type="submit" name="submitCarrierToggle" class="btn btn-default pull-right">
        <i class="process-icon-save"></i> {l s='Enregistrer' mod='snt_carriers'}
      </button>
      <button type="submit" name="submitReprovision" class="btn btn-default"
              onclick="return confirm('{l s='Re-provisionner les transporteurs manquants ou modifiés ?' mod='snt_carriers' js=1}');">
        <i class="process-icon-refresh"></i> {l s='Re-provisionner' mod='snt_carriers'}
      </button>
    </div>
  </form>
</div>

<div class="panel">
  <div class="panel-heading">
    <i class="icon-map-marker"></i> {l s='Points relais — configuration' mod='snt_carriers'}
  </div>

  <form method="post" action="{$snt_form_action|escape:'html':'UTF-8'}" class="form-horizontal">

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='Mode mock (points factices)' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <span class="switch prestashop-switch fixed-width-lg">
          <input type="radio" name="snt_relay_mock" id="snt_relay_mock_on" value="1" {if $snt_relay.mock}checked="checked"{/if}>
          <label for="snt_relay_mock_on">{l s='Oui' mod='snt_carriers'}</label>
          <input type="radio" name="snt_relay_mock" id="snt_relay_mock_off" value="0" {if !$snt_relay.mock}checked="checked"{/if}>
          <label for="snt_relay_mock_off">{l s='Non' mod='snt_carriers'}</label>
          <a class="slide-button btn"></a>
        </span>
        <p class="help-block">{l s='Activé : la recherche renvoie des points factices (dev, sans API). Désactivé : appels réels aux transporteurs.' mod='snt_carriers'}</p>
      </div>
    </div>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='Email d\'alerte équipes' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="email" name="snt_relay_alert_email" value="{$snt_relay.alert_email|escape:'html':'UTF-8'}" class="form-control" placeholder="ops@exemple.fr">
        <p class="help-block">{l s='Adresse notifiée en cas d\'indisponibilité d\'un web-service relais (throttle : 1 mail / 15 min / provider). Vide = email boutique.' mod='snt_carriers'}</p>
      </div>
    </div>

    <hr>
    <h4>{l s='Colissimo — web-service Point Retrait' mod='snt_carriers'}</h4>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='N° de contrat' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="text" name="snt_colissimo_account" value="{$snt_relay.colissimo_account|escape:'html':'UTF-8'}" class="form-control">
      </div>
    </div>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='Mot de passe API' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="password" name="snt_colissimo_password" value="" autocomplete="new-password" class="form-control"
               placeholder="{if $snt_relay.has_password}{l s='(inchangé — laisser vide pour conserver)' mod='snt_carriers'}{else}{l s='(non renseigné)' mod='snt_carriers'}{/if}">
        <p class="help-block">{l s='Laisser vide pour conserver le mot de passe déjà enregistré.' mod='snt_carriers'}</p>
      </div>
    </div>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='WSDL (optionnel)' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="text" name="snt_colissimo_wsdl" value="{$snt_relay.colissimo_wsdl|escape:'html':'UTF-8'}" class="form-control"
               placeholder="https://ws.colissimo.fr/pointretrait-ws-cxf/PointRetraitServiceWS/2.0?wsdl">
        <p class="help-block">{l s='Laisser vide pour utiliser le WSDL Colissimo par défaut.' mod='snt_carriers'}</p>
      </div>
    </div>

    <hr>
    <h4>{l s='Chronopost — web-service Point Relais' mod='snt_carriers'}</h4>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='N° de compte' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="text" name="snt_chronopost_account" value="{$snt_relay.chrono_account|escape:'html':'UTF-8'}" class="form-control">
      </div>
    </div>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='Mot de passe API' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="password" name="snt_chronopost_password" value="" autocomplete="new-password" class="form-control"
               placeholder="{if $snt_relay.chrono_has_password}{l s='(inchangé — laisser vide pour conserver)' mod='snt_carriers'}{else}{l s='(non renseigné)' mod='snt_carriers'}{/if}">
        <p class="help-block">{l s='Laisser vide pour conserver le mot de passe déjà enregistré.' mod='snt_carriers'}</p>
      </div>
    </div>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='WSDL (optionnel)' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="text" name="snt_chronopost_wsdl" value="{$snt_relay.chrono_wsdl|escape:'html':'UTF-8'}" class="form-control"
               placeholder="https://ws.chronopost.fr/recherchebt-ws-cxf/PointRelaisServiceWS?wsdl">
        <p class="help-block">{l s='Laisser vide pour utiliser le WSDL Chronopost par défaut.' mod='snt_carriers'}</p>
      </div>
    </div>

    <hr>
    <h4>{l s='Chronopost Shop2Shop — compte 2Shop (type C)' mod='snt_carriers'}</h4>
    <p class="help-block">{l s='Réseau ToShop/Shop2Shop : même web-service mais compte 2Shop + type C. Utilisé par chrono_s2s et chrono_s2s_eu.' mod='snt_carriers'}</p>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='N° de compte 2Shop' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="text" name="snt_chronopost_s2s_account" value="{$snt_relay.chrono_s2s_account|escape:'html':'UTF-8'}" class="form-control">
      </div>
    </div>

    <div class="form-group">
      <label class="control-label col-lg-3">{l s='Mot de passe API 2Shop' mod='snt_carriers'}</label>
      <div class="col-lg-9">
        <input type="password" name="snt_chronopost_s2s_password" value="" autocomplete="new-password" class="form-control"
               placeholder="{if $snt_relay.chrono_s2s_has_password}{l s='(inchangé — laisser vide pour conserver)' mod='snt_carriers'}{else}{l s='(non renseigné)' mod='snt_carriers'}{/if}">
      </div>
    </div>

    <div class="panel-footer">
      <button type="submit" name="submitRelaySettings" class="btn btn-default pull-right">
        <i class="process-icon-save"></i> {l s='Enregistrer' mod='snt_carriers'}
      </button>
    </div>
  </form>
</div>
