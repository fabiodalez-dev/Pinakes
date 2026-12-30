<?php
use App\Support\HtmlHelper;

if (!isset($all, $pageTitle, $csrfToken)) {
    throw new LogicException('Missing editor data');
}
$current ??= null;
$base = url('/admin/books/paths');
?>
<section class="pk-desk pk-paths">
  <a class="pk-desk-open" href="<?= htmlspecialchars(url('/admin/desk'), ENT_QUOTES, 'UTF-8') ?>">← <?= __('Banco e catalogo') ?></a>
  <div class="pk-desk-head">
    <h1><?= HtmlHelper::e($pageTitle) ?></h1>
    <a class="pk-desk-open" href="<?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>">+ <?= __('Nuovo percorso') ?></a>
  </div>
  <div class="pk-desk-body">
    <aside>
      <?php foreach ($all as $path): ?>
        <a class="pk-desk-row" href="<?= htmlspecialchars($base . '?id=' . (int) $path['id'], ENT_QUOTES, 'UTF-8') ?>">
          <span><strong><?= HtmlHelper::e($path['title']) ?></strong><?= $path['published'] ? __('Pubblicato') : __('Bozza') ?></span>
        </a>
      <?php endforeach ?>
    </aside>
    <div>
      <form id="path-editor" action="<?= htmlspecialchars($base, ENT_QUOTES, 'UTF-8') ?>" method="post">
        <input type="hidden" name="id" value="<?= (int) ($current['id'] ?? 0) ?>">
        <input type="hidden" name="revision" value="<?= (int) ($current['revision'] ?? 0) ?>">
        <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e($csrfToken) ?>">
        <label><?= __('Titolo') ?><input type="text" name="title" maxlength="160" required value="<?= HtmlHelper::e($current['title'] ?? '') ?>"></label>
        <label><?= __('Introduzione') ?><textarea name="introduction" rows="3" maxlength="2000"><?= HtmlHelper::e($current['introduction'] ?? '') ?></textarea></label>
        <label><?= __('Cerca per titolo o ISBN') ?><input type="search" autocomplete="off" id="path-search" maxlength="160"></label>
        <div id="path-matches" aria-live="polite"></div>
        <ol id="path-entries">
          <?php foreach (($current['entries'] ?? []) as $key => $record): ?>
            <li class="pk-desk-row"><input type="hidden" name="entries[]" value="<?= HtmlHelper::e($key) ?>"><strong><?= HtmlHelper::e($record['titolo'] ?? __('Non disponibile')) ?></strong></li>
          <?php endforeach ?>
        </ol>
        <p id="path-error" role="alert"></p>
        <div class="pk-desk-head">
          <button type="submit" value="draft"><?= !empty($current['published']) ? __('Ritira e salva come bozza') : __('Salva bozza') ?></button>
          <button type="submit" value="publish"><?= __('Pubblica') ?></button>
          <?php if (!empty($current['published'])): ?>
            <a class="pk-desk-open" href="<?= htmlspecialchars(url(route_path('catalog')) . '?browse=paths&path=' . (int) $current['id'], ENT_QUOTES, 'UTF-8') ?>"><?= __('Apri') ?> →</a>
          <?php endif ?>
        </div>
      </form>
    </div>
  </div>
</section>
<script<?= csp_nonce_attr() ?>>
(() => {
    const form = document.getElementById('path-editor');
    const search = document.getElementById('path-search');
    const matches = document.getElementById('path-matches');
    const entries = document.getElementById('path-entries');
    const error = document.getElementById('path-error');
    const labels = <?= json_encode([__('Sposta su'), __('Sposta giù'), __('Rimuovi'), __('Nessun risultato'), __('Impossibile salvare. Verifica le voci e la versione del percorso.'), __('Articolo'), __('Errore di rete')], JSON_HEX_TAG) ?>;
    function control(text, label, action) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = text;
        button.setAttribute('aria-label', label);
        button.addEventListener('click', action);
        return button;
    }
    function controls(row) {
        const actions = document.createElement('span');
        actions.append(
            control('↑', labels[0], e => { if (row.previousElementSibling) entries.insertBefore(row, row.previousElementSibling); e.currentTarget.focus(); }),
            control('↓', labels[1], e => { if (row.nextElementSibling) entries.insertBefore(row.nextElementSibling, row); e.currentTarget.focus(); }),
            control('×', labels[2], () => row.remove())
        );
        row.append(actions);
    }
    Array.from(entries.children).forEach(controls);
    function add(item) {
        if (Array.from(entries.querySelectorAll('input')).some(input => input.value === item.ref)) return;
        const row = document.createElement('li');
        row.className = 'pk-desk-row';
        const title = document.createElement('strong');
        title.textContent = item.titolo;
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'entries[]';
        input.value = item.ref;
        row.append(input, title);
        controls(row);
        entries.append(row);
        search.value = '';
        matches.replaceChildren();
        search.focus();
    }
    let timer;
    search.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
    search.addEventListener('input', () => {
        clearTimeout(timer);
        matches.replaceChildren();
        const q = search.value.trim();
        if (!q) return;
        timer = setTimeout(async () => {
            try {
                const res = await fetch(form.action + '?q=' + encodeURIComponent(q));
                if (!res.ok) throw new Error();
                const data = await res.json();
                if (q !== search.value.trim()) return;
                if (!data.length) matches.textContent = labels[3];
                for (const item of data) {
                    const text = [item.titolo, item.autore, item.anno, item.ref.startsWith('article:') ? labels[5] : ''].filter(Boolean).join(' · ');
                    matches.append(control('+ ' + text, text, () => add(item)));
                }
            } catch { if (q === search.value.trim()) matches.textContent = labels[6]; }
        }, 250);
    });
    form.addEventListener('submit', async e => {
        e.preventDefault();
        if (form.getAttribute('aria-busy') === 'true') return;
        form.setAttribute('aria-busy', 'true');
        error.textContent = '';
        const data = new FormData(form);
        data.set('action', e.submitter?.value || 'draft');
        try {
            const res = await fetch(form.action, {method: 'POST', body: data});
            if (!res.ok) { error.textContent = labels[4]; return; }
            const result = await res.json();
            location.assign(form.action + '?id=' + result.id);
        } catch { error.textContent = labels[6]; }
        finally { form.removeAttribute('aria-busy'); }
    });
})();
</script>
