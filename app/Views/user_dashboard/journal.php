<?php
use App\Support\HtmlHelper;
use App\Services\ReaderJournal;

$journal = $journal ?? [];
$journalError = $journalError ?? false;
$journalUnsaved = $journalUnsaved ?? [];
$selectedBook = $selectedBook ?? 0;
if ($journal === [] && !$journalError) {
    return;
}
$units = ['pages' => __('Pagina'), 'minutes' => __('Minuti'), 'percent' => __('Percentuale')];
$states = ['reading' => __('In lettura'), 'next' => __('Da leggere'), 'finished' => __('Terminato'), 'stopped' => __('Interrotto')];
$seen = [];
?>
<section class="container" id="reader-journal">
  <div class="section-card">
    <h2><?= __('Diario di lettura') ?></h2>
    <?php if ($journalError): ?><p role="alert"><?= !empty($journalUnsaved['conflict']) ? __('Il diario è cambiato in un’altra finestra: ora vedi l’ultima versione salvata.') : __('Salvataggio non riuscito. Controlla la posizione e riprova.') ?></p><?php endif; ?>
    <?php foreach ($journal as $entry):
        $bookId = (int) $entry['libro_id'];
        $history = isset($seen[$bookId]);
        $seen[$bookId] = true;
        $position = $entry['progress'] ?? null;
        $unit = $entry['unit'];
        $total = ReaderJournal::total($unit, $entry);
    ?>
    <details <?= !$history && $selectedBook === $bookId ? 'open' : '' ?>>
      <summary>
        <strong><?= HtmlHelper::e($entry['titolo']) ?></strong>
        <span><?= HtmlHelper::e($states[$entry['state']]) ?></span>
        <?php if ($position !== null): ?>
          <span><?= HtmlHelper::e($units[$unit]) ?> <?= (int) $position ?><?= $total === null ? '' : ' / ' . $total ?></span>
          <?php if ($total !== null && $position <= $total): ?>
            <progress aria-label="<?= HtmlHelper::e($units[$unit]) ?>" max="<?= $total ?>" value="<?= (int) $position ?>"></progress>
          <?php endif; ?>
        <?php endif; ?>
        <?php if (isset($entry['updated_at'])): ?><small><?= HtmlHelper::e(substr($entry['updated_at'], 0, 10)) ?></small><?php endif; ?>
      </summary>
      <?php if ($history): ?>
        <p><?= HtmlHelper::e((string) $entry['note']) ?></p>
      <?php else: ?>
      <form method="post" action="<?= htmlspecialchars(url('/api/user/reading'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e(\App\Support\Csrf::ensureToken()) ?>">
        <input type="hidden" name="book" value="<?= $bookId ?>">
        <input type="hidden" name="revision" value="<?= HtmlHelper::e(ReaderJournal::revision($entry)) ?>">
        <input type="hidden" name="session" value="<?= (int) ($entry['session_no'] ?? 1) ?>">
        <label><?= __('Stato') ?>
          <select name="state"><?php foreach ($states as $key => $label): ?>
            <option value="<?= $key ?>" <?= $entry['state'] === $key ? 'selected' : '' ?>><?= HtmlHelper::e($label) ?></option>
          <?php endforeach; ?></select>
        </label>
        <label><?= __('Unità di misura') ?>
          <select name="unit"><?php foreach ($units as $key => $label): ?>
            <option value="<?= $key ?>" <?= $unit === $key ? 'selected' : '' ?>><?= HtmlHelper::e($label) ?></option>
          <?php endforeach; ?></select>
        </label>
        <label><?= __('Posizione') ?>
          <input type="number" min="0" max="<?= $total ?? 999999 ?>" name="progress" data-pages="<?= ReaderJournal::total('pages', $entry) ?? 999999 ?>" value="<?= $position === null ? '' : (int) $position ?>">
        </label>
        <label class="journal-note"><?= __('Note private') ?>
          <textarea name="note" rows="2" maxlength="4000"><?= HtmlHelper::e((string) ($entry['note'] ?? '')) ?></textarea>
        </label>
        <?php if (($journalUnsaved['book'] ?? 0) === $bookId && $journalUnsaved['note'] !== '' && $journalUnsaved['note'] !== (string) ($entry['note'] ?? '')): ?>
          <label class="journal-note"><?= __('Testo non salvato: copialo se ti serve.') ?>
            <textarea rows="2" readonly><?= HtmlHelper::e($journalUnsaved['note']) ?></textarea>
          </label>
        <?php endif; ?>
        <?php if ($selectedBook === $bookId): ?>
          <?php foreach (($clubPositions ?? []) as $clubPosition): ?>
            <button type="button" class="ui-button btn-secondary" data-club-percent="<?= (int) $clubPosition['percent'] ?>">
              <?= __('Copia dal club') ?> · <?= HtmlHelper::e($clubPosition['name']) ?> · <?= (int) $clubPosition['percent'] ?>%
            </button>
          <?php endforeach ?>
        <?php endif ?>
        <button type="submit" class="ui-button btn-primary"><?= __('Salva') ?></button>
        <?php if (in_array($entry['state'], ['finished', 'stopped'], true)): ?>
          <button type="submit" name="action" value="restart" formnovalidate class="ui-button btn-secondary"><?= __('Ricomincia') ?></button>
        <?php endif; ?>
      </form>
      <?php if ($selectedBook === $bookId): ?>
        <form class="pk-reader-add" method="post" action="<?= htmlspecialchars(url('/api/user/reader-items'), ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e(\App\Support\Csrf::ensureToken()) ?>">
          <input type="hidden" name="book" value="<?= $bookId ?>">
          <label><?= __('Liste private e citazioni') ?>
            <select name="kind">
              <option value="list"><?= __('Lista privata') ?></option>
              <option value="quote"><?= __('Citazione') ?></option>
            </select>
          </label>
          <label><?= __('Nome [cosa]') ?><input type="text" name="label" required maxlength="160" list="reader-list-names"></label>
          <textarea aria-label="<?= HtmlHelper::e(__('Citazione')) ?>" name="value" maxlength="4000" hidden></textarea>
          <button type="submit" class="ui-button btn-secondary"><?= __('Aggiungi') ?></button>
        </form>
      <?php endif; ?>
      <?php endif; ?>
    </details>
    <?php endforeach; ?>
  </div>
</section>
<script<?= csp_nonce_attr() ?>>
document.querySelectorAll('.pk-reader-add select').forEach(function (choice) {
  choice.addEventListener('change', function () {
    choice.form.elements.value.hidden = choice.value !== 'quote';
    choice.form.elements.value.required = choice.value === 'quote';
  });
});
document.querySelectorAll('#reader-journal select[name=unit]').forEach(function (unit) {
  const pos = unit.form.elements.progress;
  const original = unit.value;
  unit.addEventListener('change', function () {
    pos.max = unit.value === 'percent' ? '100' : (unit.value === 'pages' ? pos.dataset.pages : '999999');
    pos.value = original === unit.value ? pos.defaultValue : '';
    pos.required = original !== unit.value && pos.defaultValue !== '';
    pos.focus();
  });
  function suggest(measure, value) {
    unit.value = measure;
    unit.dispatchEvent(new Event('change'));
    pos.value = value;
    pos.focus();
  }
  unit.form.querySelectorAll('[data-club-percent]').forEach(button => {
    button.addEventListener('click', () => suggest('percent', button.dataset.clubPercent));
  });
  const position = /^#reader-journal-(pages|minutes)-(\d{1,6})$/.exec(location.hash);
  if (position && unit.form.closest('details').open) {
    suggest(position[1], position[2]);
    history.replaceState(null, '', location.pathname + location.search + '#reader-journal');
  }
});
</script>
