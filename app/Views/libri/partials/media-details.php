<?php
use App\Support\HtmlHelper;
use App\Support\MediaDetails;

$details = $details ?? [];
$profile = $details['profile'] ?? MediaDetails::MEDIA[$book['tipo_media'] ?? 'libro'] ?? 'L';
?>
<details class="card" id="media-details">
  <summary class="card-header cursor-pointer"><?= __('Metadati specialistici') ?></summary>
  <div class="card-body form-section">
    <label class="form-label" for="details-profile"><?= __('Tipo di materiale') ?></label>
    <select name="details_profile" id="details-profile" class="form-input">
      <?php foreach (MediaDetails::profiles() as $code => $name): ?>
        <option value="<?= $code ?>" <?= $profile === $code ? 'selected' : '' ?>><?= HtmlHelper::e($name) ?></option>
      <?php endforeach; ?>
    </select>
    <div class="form-grid-2 mt-4">
      <?php foreach (MediaDetails::definitions() as $field => [$types, $label]):
          $long = MediaDetails::limit($field) > 500;
          $active = str_contains($types, $profile);
      ?>
        <div data-profiles="<?= $types ?>" <?= $active ? '' : 'hidden' ?>>
          <label for="detail-<?= $field ?>" class="form-label"><?= HtmlHelper::e($label) ?></label>
          <textarea id="detail-<?= $field ?>" name="details_fields[<?= $field ?>]" maxlength="<?= MediaDetails::limit($field) ?>" rows="<?= $long ? 4 : 1 ?>" class="form-input" <?= $active ? '' : 'disabled' ?>><?= HtmlHelper::e($details['values'][$field] ?? '') ?></textarea>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</details>
<script<?= csp_nonce_attr() ?>>
(function () {
    const media = document.getElementById('tipo_media');
    const profile = document.getElementById('details-profile');
    const map = <?= json_encode(MediaDetails::MEDIA, JSON_HEX_TAG) ?>;
    function refresh() {
        document.querySelectorAll('#media-details [data-profiles]').forEach(function (row) {
            row.hidden = !row.dataset.profiles.includes(profile.value);
            row.querySelector('textarea').disabled = row.hidden;
        });
    }
    profile.addEventListener('change', function () {
        const base = Object.keys(map).find(key => map[key] === profile.value)
            || (profile.value === 'C' ? 'libro' : 'altro');
        if (media.value !== base) {
            media.value = base;
            media.dispatchEvent(new Event('change', {bubbles: true}));
        }
        refresh();
    });
    media.addEventListener('change', function () {
        const special = (profile.value === 'C' && media.value === 'libro')
            || (['G', 'V'].includes(profile.value) && media.value === 'altro');
        if (!special) profile.value = map[media.value] || 'O';
        refresh();
    });
    refresh();
})();
</script>
