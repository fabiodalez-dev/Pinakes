<?php
use App\Support\HtmlHelper;
use App\Support\Csrf;

$readerItems = $readerItems ?? [];
if (empty($readerError) && !$readerItems) {
    return;
}
$groups = [];
foreach ($readerItems as $item) {
    $groups[$item['kind']][$item['label']][] = $item;
}
$headings = ['list' => __('Liste private'), 'quote' => __('Citazioni'), 'search' => __('Ricerche salvate')];
?>
<section id="reader-items" class="container">
  <datalist id="reader-list-names">
    <?php foreach (array_keys($groups['list'] ?? []) as $name): ?>
      <option value="<?= HtmlHelper::e((string) $name) ?>"></option>
    <?php endforeach; ?>
  </datalist>
  <?php if (!empty($readerError)): ?>
    <p role="alert"><?= __('Controlla i dati inseriti: un valore non è valido o è troppo lungo.') ?></p>
  <?php endif; ?>
  <?php foreach ($groups as $kind => $group): ?>
    <div class="section-card">
      <h2><?= HtmlHelper::e($headings[$kind]) ?></h2>
      <?php foreach ($group as $name => $rows): ?>
        <?php if ($kind !== 'search'): ?><h3><?= HtmlHelper::e((string) $name) ?></h3><?php endif; ?>
        <?php foreach ($rows as $item):
            $search = $kind === 'search';
            $href = $search ? url(route_path('catalog')) . '?' . $item['value_text']
                : url(route_path('user_dashboard')) . '?reading=' . (int) $item['libro_id'] . '#reader-journal';
        ?>
          <div class="pk-reader-row">
            <div>
              <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>"><?= HtmlHelper::e((string) ($search ? $name : $item['titolo'])) ?></a>
              <?php if ($kind === 'quote'): ?><blockquote><?= nl2br(HtmlHelper::e($item['value_text'])) ?></blockquote><?php endif; ?>
            </div>
            <form method="post" action="<?= htmlspecialchars(url('/api/user/reader-items'), ENT_QUOTES, 'UTF-8') ?>">
              <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e(Csrf::ensureToken()) ?>">
              <button type="submit" class="ui-button btn-secondary" name="remove" value="<?= (int) $item['id'] ?>"><?= __('Rimuovi') ?></button>
            </form>
          </div>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
</section>
