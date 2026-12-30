<?php
use App\Support\Csrf;
use App\Support\HtmlHelper;

if (!isset($pageTitle, $code, $queues, $queue, $branch, $branches, $checks, $rows, $hasNext, $page, $posted, $placement, $shelves, $levels, $inventory)) {
    throw new LogicException('Incomplete desk view data');
}
$location = static fn(string $name, int $number = 1, int $site = 0): string =>
    htmlspecialchars(url('/admin/desk?' . http_build_query(['queue' => $name, 'branch' => $site, 'page' => $number])), ENT_QUOTES, 'UTF-8');
?>
<section class="pk-desk">
  <a class="pk-desk-open" href="<?= htmlspecialchars(url('/admin/dashboard'), ENT_QUOTES, 'UTF-8') ?>">← <?= __('Dashboard') ?></a>
  <div class="pk-desk-head">
    <h1><?= HtmlHelper::e($pageTitle) ?></h1>
    <a class="pk-desk-open" href="<?= htmlspecialchars(url('/admin/books/paths'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Percorsi tematici') ?> →</a>
    <form method="post" action="<?= htmlspecialchars(url('/admin/desk'), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e(Csrf::ensureToken()) ?>">
      <input type="search" name="code" maxlength="80" autocomplete="off" required aria-label="<?= HtmlHelper::e(__('Tessera, inventario o ISBN')) ?>" placeholder="<?= HtmlHelper::e(__('Tessera, inventario o ISBN')) ?>" value="<?= HtmlHelper::e($code) ?>">
      <button type="submit"><?= __('Cerca') ?></button>
    </form>
  </div>
  <div class="pk-desk-body">
    <form class="pk-desk-picker" method="get" action="<?= htmlspecialchars(url('/admin/desk'), ENT_QUOTES, 'UTF-8') ?>">
      <select name="queue" aria-label="<?= HtmlHelper::e($pageTitle) ?>">
        <?php foreach ($queues as $name => $label): ?>
          <option value="<?= HtmlHelper::e($name) ?>" <?= $queue === $name ? 'selected' : '' ?>><?= HtmlHelper::e($label) ?></option>
        <?php endforeach ?>
      </select>
      <button type="submit"><?= __('Apri') ?></button>
    </form>
    <nav aria-label="<?= HtmlHelper::e($pageTitle) ?>">
      <?php foreach ($queues as $name => $label): ?>
        <?php if ($name === 'pending'): ?><h2><?= __('Prestiti') ?></h2><?php endif ?>
        <?php if ($name === 'shelves'): ?><h2><?= __('Inventario') ?></h2><?php endif ?>
        <?php if ($name === 'cover'): ?><h2><?= __('Catalogo') ?></h2><?php endif ?>
        <?php if ($name === 'system'): ?><h2><?= __('Impostazioni') ?></h2><?php endif ?>
        <a href="<?= $location($name, 1, $branch) ?>" <?= $queue === $name ? 'aria-current="page"' : '' ?>><?= HtmlHelper::e($label) ?></a>
      <?php endforeach ?>
    </nav>
    <div class="pk-desk-results">
      <div class="pk-desk-head">
        <h2><?= HtmlHelper::e($queues[$queue] ?? __('Risultati della ricerca')) ?></h2>
        <?php if ($inventory): ?>
          <a class="pk-desk-open" href="<?= htmlspecialchars(url('/admin/inventory'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Inventario') ?> →</a>
        <?php endif ?>
        <?php if ($branches || $queue === 'shelves'): ?>
          <form method="get" action="<?= htmlspecialchars(url('/admin/desk'), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="queue" value="<?= HtmlHelper::e($queue) ?>">
            <select name="branch" aria-label="<?= HtmlHelper::e(__('Sede')) ?>">
              <option value="0"><?= __('Tutte le sedi') ?></option>
              <?php foreach ($branches as $site): ?>
                <option value="<?= (int) $site['id'] ?>" <?= (int) $site['id'] === $branch ? 'selected' : '' ?>><?= HtmlHelper::e($site['nome']) ?></option>
              <?php endforeach ?>
            </select>
            <?php if ($queue === 'shelves'): ?>
              <select name="shelf" aria-label="<?= HtmlHelper::e(__('Scaffale')) ?>">
                <option value="0"><?= __('Tutti gli scaffali') ?></option>
                <?php foreach ($shelves as $shelf): ?>
                  <option value="<?= (int) $shelf['id'] ?>" <?= (int) $shelf['id'] === $placement['shelf'] ? 'selected' : '' ?>><?= HtmlHelper::e($shelf['nome'] ?: $shelf['lettera']) ?></option>
                <?php endforeach ?>
              </select>
              <select name="level" aria-label="<?= HtmlHelper::e(__('Mensola')) ?>">
                <option value="0"><?= __('Tutte le mensole') ?></option>
                <?php foreach ($levels as $level): ?>
                  <option value="<?= (int) $level['id'] ?>" <?= (int) $level['id'] === $placement['level'] ? 'selected' : '' ?>><?= HtmlHelper::e(($level['nome'] ?: $level['lettera']) . ' · ' . __('Mensola') . ' ' . $level['numero_livello']) ?></option>
                <?php endforeach ?>
              </select>
              <input name="prefix" maxlength="50" value="<?= HtmlHelper::e($placement['prefix']) ?>" aria-label="<?= HtmlHelper::e(__('Inizio collocazione')) ?>" placeholder="<?= HtmlHelper::e(__('Inizio collocazione')) ?>">
            <?php endif ?>
            <button type="submit"><?= __('Filtra') ?></button>
          </form>
        <?php endif ?>
        <?php if (in_array($queue, ['summary','cover'], true)): ?>
          <a class="pk-desk-open" href="<?= htmlspecialchars(url('/admin/books/bulk-enrich'), ENT_QUOTES, 'UTF-8') ?>"><?= __('Arricchimento Massivo') ?> →</a>
        <?php endif ?>
      </div>
      <?php if (!$rows && !$checks): ?>
        <p class="pk-desk-empty"><?= __('Nessun risultato') ?></p>
      <?php endif ?>
      <?php foreach ($checks as [$label, $value, $link]): ?>
        <a class="pk-desk-row" href="<?= htmlspecialchars(url($link), ENT_QUOTES, 'UTF-8') ?>">
          <span><?= HtmlHelper::e($label) ?><strong><?= HtmlHelper::e($value) ?></strong></span>
          <span aria-hidden="true">→</span>
        </a>
      <?php endforeach ?>
      <?php foreach ($rows as $item): ?>
        <a class="pk-desk-row" href="<?= htmlspecialchars(url('/admin/' . $item['target'] . '/' . (int) $item['id']), ENT_QUOTES, 'UTF-8') ?>">
          <span><strong><?php if (!empty($item['flagged'])): ?><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> <?php endif ?><?= HtmlHelper::e($item['title']) ?></strong>#<?= (int) $item['id'] ?><?= empty($item['detail']) ? '' : ' · ' . HtmlHelper::e($item['detail']) ?>
            <?php if (isset($item['impact'])): ?>
              <span class="pk-desk-impact">
                <?php foreach ($item['impact'] as $label => $count): ?>
                  <span><?= HtmlHelper::e($label) ?> <b><?= HtmlHelper::e((string) $count) ?></b></span>
                <?php endforeach ?>
              </span>
            <?php endif ?>
          </span>
          <span aria-hidden="true">→</span>
        </a>
      <?php endforeach ?>
      <?php if ($page > 1 || $hasNext): ?>
        <form class="pk-desk-pager" method="<?= $posted ? 'post' : 'get' ?>" action="<?= htmlspecialchars(url('/admin/desk'), ENT_QUOTES, 'UTF-8') ?>">
          <?php if ($posted): ?>
            <input type="hidden" name="csrf_token" value="<?= HtmlHelper::e(Csrf::ensureToken()) ?>">
            <input type="hidden" name="code" value="<?= HtmlHelper::e($code) ?>">
          <?php else: ?>
            <input type="hidden" name="queue" value="<?= HtmlHelper::e($queue) ?>">
            <input type="hidden" name="branch" value="<?= (int) $branch ?>">
            <?php foreach ($placement as $key => $value): ?>
              <input type="hidden" name="<?= HtmlHelper::e($key) ?>" value="<?= HtmlHelper::e((string) $value) ?>">
            <?php endforeach ?>
          <?php endif ?>
          <?php if ($page > 1): ?><button name="page" value="<?= $page - 1 ?>">← <?= __('Precedente') ?></button><?php endif ?>
          <span><?= (int) $page ?></span>
          <?php if ($hasNext): ?><button name="page" value="<?= $page + 1 ?>"><?= __('Successiva') ?> →</button><?php endif ?>
        </form>
      <?php endif ?>
    </div>
  </div>
</section>
