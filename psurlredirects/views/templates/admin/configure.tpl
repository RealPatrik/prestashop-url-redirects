<style>
  #psurlredirects .psur-tabs { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 16px; border-bottom: 1px solid #d6d6d6; }
  #psurlredirects .psur-tabs .nav-link { white-space: normal; border: 0; border-bottom: 3px solid transparent; }
  #psurlredirects .psur-tabs .nav-link[aria-current="page"] { color: #1b1b1b; border-bottom-color: #1b1b1b; font-weight: 700; background: #fff; }
  #psurlredirects .psur-tabs .nav-link:focus-visible { outline: 2px solid currentColor; outline-offset: -2px; }
  .psur-form { max-width: 800px; }
  .psur-url { overflow-wrap: anywhere; word-break: break-word; }
  .psur-table { table-layout: fixed; }
  .psur-table .psur-meta { width: 130px; }
  .psur-table .psur-action { width: 133px; }
  .psur-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
  .psur-section { margin-top: 15px; }
  .psur-table code { white-space: normal; }
  .psur-compact { margin-bottom: 0; }
  .psur-chain-notice { padding: 12px 16px; margin-bottom: 16px; border: 1px solid #e6ad58; background: #fff5e5; }
  .psur-chain-notice summary { display: list-item; cursor: pointer; }
  #psurlredirects [hidden] { display: none !important; }
  .psur-catalog-results .list-group-item { text-align: left; }
  @media (max-width: 760px) {
    .psur-table { min-width: 620px; }
  }
</style>
<div id="psurlredirects">
  {if $psur_shop_name}
    <p>Obchod <strong>{$psur_shop_name|escape:'html':'UTF-8'}</strong></p>
  {/if}
  <nav aria-label="Sekcie modulu Presmerovania URL">
    <ul class="nav nav-tabs psur-tabs">
      {foreach $psur_tabs as $key => $tab}
        <li class="nav-item">
          <a class="nav-link{if $key === $psur_tab} active{/if}" href="{$tab.url|escape:'html':'UTF-8'}"{if $key === $psur_tab} aria-current="page"{/if}>{$tab.label|escape:'html':'UTF-8'}</a>
        </li>
      {/foreach}
    </ul>
  </nav>

  {foreach $psur_alerts as $alert}
    <div class="alert alert-{$alert.kind|escape:'html':'UTF-8'}" role="status">
      {$alert.text|escape:'html':'UTF-8'}
      {if !empty($alert.details)}
        <details class="psur-section">
          <summary>Zobraziť hlásenia importu</summary>
          <ul class="psur-url">
            {foreach $alert.details as $message}
              <li>{$message|escape:'html':'UTF-8'}</li>
            {/foreach}
          </ul>
        </details>
      {/if}
    </div>
  {/foreach}

  {if $psur_available && $psur_tab === 'rules' && !$psur_editing}
    {if $psur_chain_count}
      <details class="psur-chain-notice">
        <summary>Reťazce presmerovaní ({$psur_chain_count|escape:'html':'UTF-8'})</summary>
        <p class="psur-section">Ak chcete reťazec skrátiť, nastavte konečnú URL priamo ako cieľ.</p>
        <ul class="psur-url">
          {foreach $psur_chains as $source => $next}
            <li><code>{$source|escape:'html':'UTF-8'}</code> → <code>{$next|escape:'html':'UTF-8'}</code> → ďalší cieľ</li>
          {/foreach}
        </ul>
        {if $psur_chain_count > 10}
          <p>Zobrazuje sa prvých 10. Počet presmerovaní od každého zdroja nájdete v zozname pravidiel.</p>
        {/if}
      </details>
    {/if}

    <div class="panel card">
      <div class="card-body">
        <div class="psur-actions" aria-label="Zobrazenie pravidiel">
          <a class="btn {if $psur_grouped || $psur_group_target}btn-default btn-outline-secondary{else}btn-primary{/if}" href="{$psur_rules_url|escape:'html':'UTF-8'}">Všetky pravidlá</a>
          <a class="btn {if $psur_grouped || $psur_group_target}btn-primary{else}btn-default btn-outline-secondary{/if}" href="{$psur_targets_url|escape:'html':'UTF-8'}">Zoskupiť podľa cieľa</a>
        </div>

        {if $psur_group_target}
          <p class="psur-section psur-url">Zdroje smerujúce na <strong>{$psur_group_target|escape:'html':'UTF-8'}</strong></p>
        {/if}

        <form class="psur-section" method="get" action="{$psur_filter_url|escape:'html':'UTF-8'}">
          {foreach $psur_filter_fields as $key => $value}
            <input type="hidden" name="{$key|escape:'html':'UTF-8'}" value="{$value|escape:'html':'UTF-8'}">
          {/foreach}
          <label for="psur-search">Hľadať v zdrojoch a cieľoch</label>
          <div class="input-group">
            <input id="psur-search" class="form-control" type="search" name="psur_search" value="{$psur_search|escape:'html':'UTF-8'}" maxlength="4096">
            <span class="input-group-append input-group-btn">
              <button class="btn btn-default btn-outline-secondary" type="submit">Hľadať</button>
            </span>
          </div>
        </form>

        {if $psur_rows}
          <div class="table-responsive psur-section">
            <table class="table psur-table">
              <thead>
                <tr>
                  {if !$psur_grouped}<th scope="col">Zdrojová URL</th>{/if}
                  <th scope="col">Cieľová URL</th>
                  {if $psur_grouped}
                    <th scope="col" class="psur-meta">Aktívne / všetky</th>
                  {else}
                    <th scope="col" class="psur-meta">HTTP / stav</th>
                  {/if}
                  <th scope="col" class="psur-action">Akcia</th>
                </tr>
              </thead>
              <tbody>
                {foreach $psur_rows as $row}
                  <tr>
                    {if !$psur_grouped}<td class="psur-url"><code>{$row.source|escape:'html':'UTF-8'}</code></td>{/if}
                    <td class="psur-url">
                      <code>{$row.target|escape:'html':'UTF-8'}</code>
                      {if !empty($row.catalog_label)}<div class="text-muted">{$row.catalog_label|escape:'html':'UTF-8'}</div>{/if}
                    </td>
                    {if $psur_grouped}
                      <td>{$row.active|escape:'html':'UTF-8'} / {$row.count|escape:'html':'UTF-8'}</td>
                    {else}
                      <td>
                        {$row.status|escape:'html':'UTF-8'} · {if $row.active}Aktívne{else}Neaktívne{/if}
                        {if $row.depth > 1}
                          <div class="text-warning">Presmerovaní: {$row.depth|escape:'html':'UTF-8'}</div>
                        {/if}
                      </td>
                    {/if}
                    <td><a href="{$row.link|escape:'html':'UTF-8'}">{if $psur_grouped}Zobraziť zdroje{else}Upraviť{/if}</a></td>
                  </tr>
                {/foreach}
              </tbody>
            </table>
          </div>
          {if $psur_pages > 1}
            <div class="psur-actions psur-section" aria-label="Stránkovanie">
              <span>Strana {$psur_page|escape:'html':'UTF-8'} z {$psur_pages|escape:'html':'UTF-8'}</span>
              {if $psur_prev}<a class="btn btn-default btn-outline-secondary" href="{$psur_prev|escape:'html':'UTF-8'}">Predchádzajúca</a>{/if}
              {if $psur_next}<a class="btn btn-default btn-outline-secondary" href="{$psur_next|escape:'html':'UTF-8'}">Nasledujúca</a>{/if}
            </div>
          {/if}
        {else}
          <p class="psur-section">Žiadne pravidlá na zobrazenie.</p>
        {/if}
      </div>
    </div>

  {elseif $psur_available && ($psur_tab === 'add' || $psur_editing)}
    <div class="panel card psur-form" id="psur-editor">
      {if $psur_editing}<div class="panel-heading card-header">Upraviť pravidlo</div>{/if}
      <div class="card-body">
        <form id="psur-rule-form" method="post" action="{$psur_action_url|escape:'html':'UTF-8'}">
          <input type="hidden" name="psur_token" value="{$psur_token|escape:'html':'UTF-8'}">
          <input type="hidden" name="original" value="{$psur_form.original|escape:'html':'UTF-8'}">
          <input type="hidden" name="version" value="{$psur_form.version|escape:'html':'UTF-8'}">
          <div class="form-group">
            <label for="psur-source">Zdrojová URL</label>
            <input class="form-control" type="text" id="psur-source" name="source" required maxlength="4096" value="{$psur_form.source|escape:'html':'UTF-8'}" placeholder="{$psur_shop_path|escape:'html':'UTF-8'}stara-stranka" aria-describedby="psur-source-help">
            <small id="psur-source-help" class="form-text text-muted">Cesta od koreňa domény alebo úplná URL tohto obchodu. Zdroj s parametrami má prednosť pri presnej zhode.</small>
          </div>
          <div class="form-group">
            <label for="psur-target-type">Typ cieľa</label>
            <select class="form-control" id="psur-target-type" name="target_type">
              {foreach $psur_catalog_types as $type => $label}
                <option value="{$type|escape:'html':'UTF-8'}"{if $psur_form.target_type === $type} selected{/if}>{$label|escape:'html':'UTF-8'}</option>
              {/foreach}
            </select>
          </div>
          <div class="form-group" id="psur-manual-target"{if $psur_form.target_type !== 'url'} hidden{/if}>
            <label for="psur-target">Cieľová URL</label>
            <input class="form-control" type="text" id="psur-target" name="target"{if $psur_form.target_type === 'url'} required{else} disabled{/if} maxlength="4096" value="{$psur_form.target|escape:'html':'UTF-8'}" placeholder="{$psur_shop_path|escape:'html':'UTF-8'}nova-stranka?utm_source=archiv&amp;lang=sk" aria-describedby="psur-target-help">
            <small id="psur-target-help" class="form-text text-muted">Cesta alebo úplná HTTP či HTTPS adresa vrátane parametrov a kotvy.</small>
          </div>
          <div id="psur-catalog-target"{if $psur_form.target_type === 'url'} hidden{/if}>
            <div class="form-group">
              <input type="hidden" name="target_id" value="{$psur_form.target_id|escape:'html':'UTF-8'}">
              <label for="psur-catalog-search">Vyhľadať v katalógu</label>
              <div class="input-group">
                <input class="form-control" type="search" id="psur-catalog-search" maxlength="100">
                <span class="input-group-append input-group-btn">
                  <button type="button" class="btn btn-default btn-outline-secondary" id="psur-catalog-find">Hľadať</button>
                </span>
              </div>
              <div class="psur-catalog-results list-group" id="psur-catalog-results" aria-label="Výsledky vyhľadávania" role="group" hidden></div>
              <p class="form-text text-muted" id="psur-catalog-message" role="status"></p>
              <p id="psur-catalog-selection"{if !$psur_catalog_selection} hidden{/if}>Vybrané <strong>{$psur_catalog_selection|escape:'html':'UTF-8'}</strong></p>
            </div>
            <div class="form-group">
              <label for="psur-catalog-suffix">Parametre alebo kotva (voliteľné)</label>
              <input class="form-control" type="text" id="psur-catalog-suffix" name="catalog_suffix" maxlength="4095" value="{$psur_form.catalog_suffix|escape:'html':'UTF-8'}" placeholder="?utm_source=archiv#popis">
            </div>
          </div>
          <div class="form-group">
            <label class="psur-compact">
              <input type="checkbox" name="forward_query" value="1" aria-describedby="psur-forward-help"{if !empty($psur_form.forward_query)} checked{/if}>
              Preniesť parametre z pôvodnej URL
            </label>
            <small id="psur-forward-help" class="form-text text-muted">Pridá napríklad utm_source alebo gclid zo zdroja. Pri rovnakom názve má prednosť hodnota v cieli.</small>
          </div>
          <div class="row">
            <div class="form-group col-sm-8">
              <label for="psur-status">HTTP kód</label>
              <select class="form-control" id="psur-status" name="status">
                {foreach $psur_statuses as $code => $label}
                  <option value="{$code|escape:'html':'UTF-8'}" {if $psur_form.status == $code}selected{/if}>{$label|escape:'html':'UTF-8'}</option>
                {/foreach}
              </select>
            </div>
            <div class="form-group col-sm-4">
              <label for="psur-active">Stav</label>
              <select class="form-control" id="psur-active" name="active">
                <option value="1" {if $psur_form.active == '1'}selected{/if}>Aktívne</option>
                <option value="0" {if $psur_form.active != '1'}selected{/if}>Neaktívne</option>
              </select>
            </div>
          </div>
          <div class="psur-actions">
            <button type="submit" class="btn btn-primary" name="psur_action" value="save">Uložiť pravidlo</button>
            {if $psur_editing}<a href="{$psur_tabs.rules.url|escape:'html':'UTF-8'}">Späť na pravidlá</a>{/if}
          </div>
        </form>

        {if $psur_editing}
          <hr>
          <form method="post" action="{$psur_action_url|escape:'html':'UTF-8'}">
            <input type="hidden" name="psur_token" value="{$psur_token|escape:'html':'UTF-8'}">
            <input type="hidden" name="original" value="{$psur_form.original|escape:'html':'UTF-8'}">
            <input type="hidden" name="version" value="{$psur_form.version|escape:'html':'UTF-8'}">
            <div class="psur-actions">
              <label class="psur-compact"><input type="checkbox" name="confirm_delete" value="1" required> Potvrdzujem odstránenie tohto pravidla</label>
              <button class="btn btn-outline-danger" type="submit" name="psur_action" value="delete">Odstrániť pravidlo</button>
            </div>
          </form>
        {/if}
      </div>
    </div>
    <script src="{$psur_catalog_script|escape:'html':'UTF-8'}" defer></script>

  {elseif $psur_available && $psur_tab === 'csv'}
    {if $psur_chain_count}
      <p class="alert alert-warning" role="status">
        <a href="{$psur_tabs.rules.url|escape:'html':'UTF-8'}">Zobraziť reťazce presmerovaní ({$psur_chain_count|escape:'html':'UTF-8'})</a>
      </p>
    {/if}
    <div class="panel card psur-form">
      <div class="card-body">
        <h3>Import CSV</h3>
        <form method="post" enctype="multipart/form-data" action="{$psur_action_url|escape:'html':'UTF-8'}">
          <input type="hidden" name="psur_token" value="{$psur_token|escape:'html':'UTF-8'}">
          <div class="form-group">
            <label for="psur-csv">CSV súbor</label>
            <input class="form-control-file" type="file" id="psur-csv" name="psur_csv" accept=".csv,text/csv,text/plain,text/tab-separated-values" required aria-describedby="psur-csv-help">
            <small id="psur-csv-help" class="form-text text-muted">UTF-8, najviac 5 MB alebo nižší limit hostingu. Povinné sú stĺpce <code>source</code> a <code>target</code>. Existujúce zdroje sa preskočia.</small>
          </div>
          <div class="psur-actions">
            <button type="submit" class="btn btn-primary" name="psur_action" value="import">Importovať CSV</button>
            <button type="submit" class="btn btn-default btn-outline-secondary" form="psur-csv-export" name="psur_action" value="example">Stiahnuť vzor CSV</button>
          </div>
        </form>
        <hr>
        <h3>Export CSV</h3>
        <form id="psur-csv-export" method="post" action="{$psur_action_url|escape:'html':'UTF-8'}">
          <input type="hidden" name="psur_token" value="{$psur_token|escape:'html':'UTF-8'}">
          <button type="submit" class="btn btn-default btn-outline-secondary" name="psur_action" value="export">Exportovať všetky pravidlá do CSV</button>
        </form>
      </div>
    </div>
  {/if}
</div>
