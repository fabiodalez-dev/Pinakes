<div class="space-y-3">
    <label class="form-label" for="public_description"><?= htmlspecialchars(__('Descrizione pubblica'), ENT_QUOTES, 'UTF-8') ?></label>
    <textarea id="public_description" name="public_description" rows="4" maxlength="4000" class="form-input"><?= htmlspecialchars((string) ($editore['public_description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
    <label class="form-label" for="publisher_logo"><?= htmlspecialchars(__('Logo'), ENT_QUOTES, 'UTF-8') ?> · PNG, JPEG, WebP · 5 MB</label>
    <input id="publisher_logo" class="form-input" type="file" name="publisher_logo" accept="image/png,image/jpeg,image/webp">
    <?php if (!empty($editore['logo_png'])): ?>
        <img style="max-width:180px;max-height:100px;object-fit:contain" src="data:image/png;base64,<?= htmlspecialchars($editore['logo_png'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars(__('Anteprima logo'), ENT_QUOTES, 'UTF-8') ?>">
        <label><input type="checkbox" name="remove_logo" value="1"> <?= htmlspecialchars(__('Rimuovi logo'), ENT_QUOTES, 'UTF-8') ?></label>
    <?php endif; ?>
</div>
