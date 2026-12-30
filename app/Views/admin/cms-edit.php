<?php
/** @var string $title */
/** @var array $pageData */
$cmsUploadMax = \App\Controllers\Admin\CmsAdminController::uploadLimit();
?>
<div class="max-w-7xl mx-auto py-6 px-4">
  <?php
// Shared page anatomy; existing contextual controls are retained verbatim.
$workspaceHeader = [];
ob_start();
?><h1 class="pk-workspace-header__title text-2xl font-bold text-gray-900 flex items-center gap-3"><?php
$workspaceHeader['titleOpen'] = (string) ob_get_clean();
ob_start();
?>

          <?= htmlspecialchars($title) ?>
        <?php
$workspaceHeader['title'] = (string) ob_get_clean();
ob_start();
?>

        <p class="mt-1 text-sm text-gray-600">
          <?= __("Modifica il contenuto e le impostazioni della pagina") ?>
        </p>



    <?php if(isset($_GET['saved'])): ?>
      <div class="mt-4 p-4 bg-green-50 text-green-800 border border-green-200 rounded-xl" role="alert">
        <i class="fas fa-check-circle mr-2"></i><?= __("Pagina aggiornata con successo.") ?>
      </div>
    <?php endif; ?>
    <?php if(isset($_GET['error']) && $_GET['error']==='csrf'): ?>
      <div class="mt-4 p-4 bg-red-50 text-red-800 border border-red-200 rounded-xl" role="alert">
        <i class="fas fa-exclamation-triangle mr-2"></i><?= __("CSRF non valido.") ?>
      </div>
    <?php elseif(isset($_GET['error'])): ?>
      <div class="mt-4 p-4 bg-red-50 text-red-800 border border-red-200 rounded-xl" role="alert">
        <i class="fas fa-exclamation-triangle mr-2"></i><?= __("Errore durante il salvataggio.") ?>
      </div>
    <?php endif; ?>
  <?php
$workspaceHeader['context'] = (string) ob_get_clean();
ob_start();
?><a href="<?= htmlspecialchars(url('/admin/settings?tab=cms'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-white border border-gray-300 text-gray-700 hover:bg-gray-50 text-sm font-medium transition-colors">
        <i class="fas fa-arrow-left"></i>
        <?= __("Torna alle Impostazioni") ?>
      </a><?php
$workspaceHeader['back'] = (string) ob_get_clean();
ob_start();
?>


    <?php
$workspaceHeader['actions'] = (string) ob_get_clean();
require dirname(__DIR__, 3) . '/app/Views/partials/workspace-header.php';
unset($workspaceHeader);
?>

  <form method="post" action="<?= htmlspecialchars(url('/admin/cms/' . rawurlencode($pageData['slug']) . '/update'), ENT_QUOTES, 'UTF-8') ?>" class="space-y-6">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(App\Support\Csrf::ensureToken(), ENT_QUOTES, 'UTF-8'); ?>">

    <!-- Titolo -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-heading text-blue-600"></i>
          <?= __("Titolo Pagina") ?>
        </h2>
        <p class="text-sm text-gray-600 mt-1"><?= __("Il titolo principale della pagina") ?></p>
      </div>
      <div class="p-6">
        <input
          type="text"
          name="title"
          class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
          value="<?= htmlspecialchars($pageData['title'], ENT_QUOTES, 'UTF-8') ?>"
          required
          placeholder="<?= htmlspecialchars(__("Inserisci il titolo"), ENT_QUOTES, 'UTF-8') ?>">
      </div>
    </div>

    <!-- Immagine -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-image text-purple-600"></i>
          <?= __("Immagine") ?>
        </h2>
        <p class="text-sm text-gray-600 mt-1"><?= __("Immagine di copertina della pagina (opzionale)") ?></p>
      </div>
      <div class="p-6 space-y-4">
        <div id="image-preview" class="<?= !empty($pageData['image']) ? '' : 'hidden' ?>">
          <img
            id="preview-img"
            src="<?= htmlspecialchars(!empty($pageData['image']) ? url((string) $pageData['image']) : '', ENT_QUOTES, 'UTF-8') ?>"
            alt="<?= htmlspecialchars(__("Anteprima"), ENT_QUOTES, 'UTF-8') ?>"
            class="max-w-full h-auto rounded-xl border border-gray-200"
            style="max-height: 300px;">
          <button
            type="button"
            id="remove-image-btn"
            class="mt-3 inline-flex items-center gap-2 text-sm text-red-600 hover:text-red-800 transition-colors">
            <i class="fas fa-trash"></i><?= __("Rimuovi immagine") ?>
          </button>
        </div>

        <div id="uppy-container"></div>

        <input
          type="hidden"
          name="image"
          id="image-url"
          value="<?= htmlspecialchars($pageData['image'] ?? '', ENT_QUOTES, 'UTF-8') ?>">

        <p class="text-sm text-gray-500">
          <i class="fas fa-info-circle mr-1"></i>
          <?= htmlspecialchars(sprintf(__("Formati supportati: JPG, PNG, GIF, WebP. Dimensione massima: %s"), \App\Controllers\Admin\CmsAdminController::formatBytes($cmsUploadMax)), ENT_QUOTES, 'UTF-8') ?>
        </p>
      </div>
    </div>

    <!-- Contenuto -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-align-left text-green-600"></i>
          <?= __("Contenuto") ?>
        </h2>
        <p class="text-sm text-gray-600 mt-1"><?= __("Usa l'editor per formattare il testo, aggiungere link, immagini e altro") ?></p>
      </div>
      <div class="p-6">
        <textarea
          name="content"
          id="tinymce-editor"
          class="w-full"><?= htmlspecialchars($pageData['content']) ?></textarea>
      </div>
    </div>

    <!-- Meta Description -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-search text-orange-600"></i>
          <?= __("SEO - Meta Description") ?>
        </h2>
      </div>
      <div class="p-6 space-y-4">
        <textarea
          name="meta_description"
          class="block w-full rounded-xl border-gray-300 focus:border-gray-500 focus:ring-gray-500 text-sm py-3 px-4"
          rows="3"
          placeholder="<?= htmlspecialchars(__("Breve descrizione per i motori di ricerca (max 160 caratteri)"), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($pageData['meta_description'] ?? '') ?></textarea>
        <p class="text-sm text-gray-500">
          <i class="fas fa-lightbulb mr-1"></i>
          <?= __("Questa descrizione apparirà nei risultati di ricerca di Google") ?>
        </p>
      </div>
    </div>

    <!-- Stato -->
    <div class="bg-white rounded-3xl shadow-xl border border-gray-200">
      <div class="border-b border-gray-200 px-6 py-4">
        <h2 class="text-xl font-semibold text-gray-900 flex items-center gap-2">
          <i class="fas fa-toggle-on text-indigo-600"></i>
          <?= __("Stato") ?>
        </h2>
      </div>
      <div class="p-6">
        <label class="inline-flex items-center gap-2 cursor-pointer">
          <input
            type="checkbox"
            name="is_active"
            value="1"
            class="rounded border-gray-300 text-gray-900 focus:ring-gray-500"
            <?= $pageData['is_active'] ? 'checked' : '' ?>>
          <span class="text-sm text-gray-700"><?= __("Pagina attiva (visibile sul sito)") ?></span>
        </label>
      </div>
    </div>

    <!-- Pulsanti -->
    <div class="pk-form-actions flex items-center justify-between">
      <a href="<?= htmlspecialchars(url('/' . rawurlencode($pageData['slug'])), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-white border border-gray-300 text-gray-700 hover:bg-gray-50 text-sm font-medium transition-colors">
        <i class="fas fa-eye"></i><?= __("Anteprima") ?>
      </a>
      <button type="submit" class="inline-flex items-center gap-2 px-6 py-2.5 rounded-xl bg-gray-900 text-white hover:bg-gray-800 text-sm font-medium transition-colors">
        <i class="fas fa-save"></i><?= __("Salva Modifiche") ?>
      </button>
    </div>
  </form>
</div>

<!-- TinyMCE -->
<script<?= csp_nonce_attr() ?> src="<?= htmlspecialchars(assetUrl('tinymce/tinymce.min.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script<?= csp_nonce_attr() ?>>
document.addEventListener('DOMContentLoaded', function() {
  if (window.tinymce) {
   tinymce.init({
     selector: '#tinymce-editor',
     // #299: never rewrite URLs against the admin page's base_url — it
     // prefixes links/placeholders with /admin and double-prefixes on re-edit.
     convert_urls: false,
     base_url: <?= json_encode(assetUrl('tinymce'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
     suffix: '.min',
     language: <?= json_encode(tinymce_language(), JSON_HEX_TAG) ?>,
     model: 'dom',
     license_key: 'gpl',
     height: 500,
     menubar: true,
     plugins: [
       'advlist', 'autolink', 'lists', 'link', 'image', 'charmap', 'preview',
       'anchor', 'searchreplace', 'visualblocks', 'code', 'fullscreen',
       'insertdatetime', 'media', 'table', 'help', 'wordcount'
     ],
     toolbar: 'undo redo | styles | bold italic underline strikethrough | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | link image | removeformat | help',
     style_formats: [
       { title: <?= json_encode(__("Paragraph"), JSON_HEX_TAG) ?>, format: 'p' },
       { title: <?= json_encode(__("Heading 1"), JSON_HEX_TAG) ?>, format: 'h1' },
       { title: <?= json_encode(__("Heading 2"), JSON_HEX_TAG) ?>, format: 'h2' },
       { title: <?= json_encode(__("Heading 3"), JSON_HEX_TAG) ?>, format: 'h3' },
       { title: <?= json_encode(__("Heading 4"), JSON_HEX_TAG) ?>, format: 'h4' },
       { title: <?= json_encode(__("Heading 5"), JSON_HEX_TAG) ?>, format: 'h5' },
       { title: <?= json_encode(__("Heading 6"), JSON_HEX_TAG) ?>, format: 'h6' }
     ],
     content_css: <?= json_encode(assetUrl('css/tinymce-content.css'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
     branding: false,
     promotion: false
   });
 }
});
</script>

<!-- Uppy - CSS bundled in vendor.css, JS bundled in vendor.bundle.js -->
<script<?= csp_nonce_attr() ?>>
document.addEventListener('DOMContentLoaded', function() {
  // Use globally available Uppy from vendor.bundle.js
  const { Uppy } = window;
  const Dashboard = window.UppyDashboard;
  const XHRUpload = window.UppyXHRUpload;

  const uppy = new Uppy({
    restrictions: {
      maxFileSize: <?= (int) $cmsUploadMax ?>,
      allowedFileTypes: ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp']
    },
    // Upload as soon as the image is chosen: with a manual "Upload" step, an
    // image picked and followed by Save was never sent, and the page was
    // saved without it.
    autoProceed: true
  })
  .use(Dashboard, {
    inline: true,
    target: '#uppy-container',
    height: 300,
    proudlyDisplayPoweredByUppy: false,
    locale: {
      strings: {
        dropPasteFiles: <?= json_encode(__("Trascina qui l'immagine o %{browse}"), JSON_HEX_TAG) ?>,
        dropPasteImport: <?= json_encode(__("Trascina qui l'immagine, %{browse} o importa da"), JSON_HEX_TAG) ?>,
        browse: <?= json_encode(__("sfoglia"), JSON_HEX_TAG) ?>,
        uploadXFiles: {
          0: <?= json_encode(__("Carica %{smart_count} file"), JSON_HEX_TAG) ?>,
          1: <?= json_encode(__("Carica %{smart_count} file"), JSON_HEX_TAG) ?>
        }
      }
    }
  })
  .use(XHRUpload, {
    endpoint: window.BASE_PATH + '/admin/cms/upload',
    fieldName: 'file',
    headers: {
      'X-CSRF-Token': document.querySelector('input[name="csrf_token"]').value
    }
  });

  const uploadFailed = (message) => {
    const text = message || <?= json_encode(__("Il caricamento dell'immagine non è riuscito."), JSON_HEX_TAG) ?>;
    if (window.SwalApp && window.SwalApp.error) window.SwalApp.error(undefined, text);
    else alert(text);
  };
  uppy.on('restriction-failed', (file, error) => uploadFailed(error && error.message));
  uppy.on('upload-error', (file, error, response) => {
    const body = response && response.body ? response.body : null;
    uploadFailed((body && body.error) || (error && error.message));
  });

  // Save waits for an upload still running, so the image is never left
  // behind. It waits on Uppy's own state, not on one event: a finished, failed,
  // cancelled or removed upload all end the wait, so Save never hangs.
  const inFlight = () => uppy.getFiles().filter((f) => !(f.progress && f.progress.uploadComplete) && !f.error);
  const uploadsSettled = () => new Promise((resolve) => {
    const events = ['complete', 'upload-success', 'upload-error', 'cancel-all', 'file-removed'];
    const done = (ok) => { events.forEach((e) => uppy.off(e, check)); uppy.off('error', fail); resolve(ok); };
    const check = () => { if (inFlight().length === 0) done(true); };
    const fail = () => done(false);
    events.forEach((e) => uppy.on(e, check));
    uppy.on('error', fail);
    check();
  });
  uppy.on('error', (error) => uploadFailed(error && error.message));
  const pageForm = document.getElementById('image-url').form;
  if (pageForm) {
    pageForm.addEventListener('submit', (event) => {
      if (inFlight().length === 0) return;
      event.preventDefault();
      const submitBtn = pageForm.querySelector('button[type="submit"]:last-of-type');
      if (submitBtn) submitBtn.disabled = true;
      const running = Object.keys(uppy.getState().currentUploads || {}).length > 0;
      if (!running) Promise.resolve(uppy.upload()).catch(() => {}); // the error is shown by the 'error' handler
      uploadsSettled().then((ok) => {
        if (submitBtn) submitBtn.disabled = false;
        if (!ok || uppy.getFiles().some((f) => f.error)) return; // the error is already on screen
        pageForm.submit();
      });
    });
  }

  uppy.on('upload-success', (file, response) => {
    // A file the user removed while it was uploading must not come back.
    if (!file || !uppy.getFile(file.id)) return;
    const imageUrl = response && response.body ? response.body.url : '';
    if (!imageUrl) { uploadFailed(response && response.body && response.body.error); return; }
    // Stored as the site-relative /uploads/cms/… path; shown with the base path
    // of a sub-folder install.
    document.getElementById('image-url').value = imageUrl;
    document.getElementById('preview-img').src = (window.BASE_PATH || '') + imageUrl;
    document.getElementById('image-preview').classList.remove('hidden');
  });
  // Clear only once Uppy has finished with the file: clearing inside
  // upload-success removed it while Uppy was still updating its state
  // ("Cannot read properties of undefined (reading 'error')").
  uppy.on('complete', () => {
    setTimeout(() => uppy.clear(), 0);
  });

  // Remove image button
  const removeBtn = document.getElementById('remove-image-btn');
  if (removeBtn) {
    removeBtn.addEventListener('click', function() {
      // An image still uploading is cancelled too: its late answer would
      // otherwise write the removed image back.
      uppy.cancelAll();
      document.getElementById('image-url').value = '';
      document.getElementById('preview-img').src = '';
      document.getElementById('image-preview').classList.add('hidden');
    });
  }
});
</script>

<style<?= csp_nonce_attr() ?>>
.uppy-Dashboard-inner {
  border: 2px dashed #d1d5db;
  border-radius: 12px;
}

.uppy-Dashboard-AddFiles {
  border: none;
}
</style>
