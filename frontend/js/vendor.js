// Vendor libraries bundle for modern library management system
import flatpickr from 'flatpickr';
import 'flatpickr/dist/flatpickr.min.css';
import { Italian } from 'flatpickr/dist/l10n/it.js';
import { english } from 'flatpickr/dist/l10n/default.js';
import { German } from 'flatpickr/dist/l10n/de.js';
import { French } from 'flatpickr/dist/l10n/fr.js';
import { Danish } from 'flatpickr/dist/l10n/da.js';
import { Russian } from 'flatpickr/dist/l10n/ru.js';
import 'sweetalert2/dist/sweetalert2.min.css';

// Uppy - file upload library (all self-hosted, no CDN)
import * as UppyCore from '@uppy/core';
import '@uppy/core/dist/style.min.css';
import * as Dashboard from '@uppy/dashboard';
import '@uppy/dashboard/dist/style.min.css';
import * as DragDrop from '@uppy/drag-drop';
import '@uppy/drag-drop/dist/style.min.css';
import * as ProgressBar from '@uppy/progress-bar';
import '@uppy/progress-bar/dist/style.min.css';
import * as XHRUpload from '@uppy/xhr-upload';
import * as ThumbnailGenerator from '@uppy/thumbnail-generator';

import Choices from 'choices.js';
import 'choices.js/public/assets/styles/choices.min.css';
// Use the JavaScript-only ESM build. The package default is `*.esm.all.js`,
// which injects its own <style> element at runtime and is therefore rejected
// by our nonce-based CSP. SweetAlert's stylesheet is already extracted into
// vendor.css by the explicit import above.
import Swal from 'sweetalert2/dist/sweetalert2.esm.js';
import '@fortawesome/fontawesome-free/css/all.min.css';

// Chart.js - charting library (self-hosted, no CDN)
import Chart from 'chart.js/auto';

// DOMPurify - XSS sanitization library (self-hosted, no CDN)
import DOMPurify from 'dompurify';

// DataTables and extensions
import DataTable from 'datatables.net';
import 'datatables.net-dt/css/dataTables.dataTables.min.css';
import 'datatables.net-responsive';
import 'datatables.net-responsive-dt';
import 'datatables.net-responsive-dt/css/responsive.dataTables.min.css';
import 'datatables.net-buttons';
import 'datatables.net-buttons-dt';
import 'datatables.net-buttons/js/buttons.html5.mjs';
import 'datatables.net-buttons/js/buttons.print.mjs';
import 'datatables.net-buttons-dt/css/buttons.dataTables.min.css';
import 'datatables.net-select';
import 'datatables.net-select-dt';
import 'datatables.net-select-dt/css/select.dataTables.min.css';
import 'datatables.net-searchpanes';
import 'datatables.net-searchpanes-dt';
import 'datatables.net-searchpanes-dt/css/searchPanes.dataTables.min.css';
import 'datatables.net-searchbuilder';
import 'datatables.net-searchbuilder-dt';
import 'datatables.net-searchbuilder-dt/css/searchBuilder.dataTables.min.css';

// DataTables export dependencies
import JSZip from 'jszip';
import pdfMake from 'pdfmake/build/pdfmake';
import pdfFonts from 'pdfmake/build/vfs_fonts';
// pdfmake v0.2.x exports the vfs on `vfs`, not `pdfMake.vfs`
pdfMake.vfs = (pdfFonts && (pdfFonts.vfs || (pdfFonts.pdfMake && pdfFonts.pdfMake.vfs))) || pdfMake.vfs;

// Make libraries available globally - use default exports
window.Uppy = UppyCore.default || UppyCore;
window.UppyCore = UppyCore.default || UppyCore;
window.UppyDashboard = Dashboard.default || Dashboard;
window.UppyDragDrop = DragDrop.default || DragDrop;
window.UppyProgressBar = ProgressBar.default || ProgressBar;
window.UppyXHRUpload = XHRUpload.default || XHRUpload;
// #292: native Uppy image preview for DragDrop uploaders (Dashboard has it
// built in; DragDrop does not). Emits 'thumbnail:generated' with a blob: URL,
// which is fine under img-src (the CSP only ever blocked blob: on connect-src).
window.UppyThumbnailGenerator = ThumbnailGenerator.default || ThumbnailGenerator;
window.Choices = Choices;
window.Swal = Swal;
window.Chart = Chart;
window.DOMPurify = DOMPurify;

// Flatpickr with localization support
window.flatpickr = flatpickr;
window.flatpickrLocales = {
  it: Italian,
  en: english,
  de: German,
  fr: French,
  da: Danish,
  ru: Russian
};
// The library's own files leave these labels in English.
Object.entries({
  it: ['Mese', 'Anno', 'Ora', 'Minuti'],
  de: ['Monat', 'Jahr', 'Stunde', 'Minute'],
  fr: ['Mois', 'Année', 'Heure', 'Minute'],
  da: ['Måned', 'År', 'Time', 'Minut'],
  ru: ['Месяц', 'Год', 'Часы', 'Минуты']
}).forEach(([code, [monthAriaLabel, yearAriaLabel, hourAriaLabel, minuteAriaLabel]]) => {
  Object.assign(window.flatpickrLocales[code], { monthAriaLabel, yearAriaLabel, hourAriaLabel, minuteAriaLabel });
});
flatpickr.localize(english); // Neutral default; flatpickr-init.js sets the real locale per input from the app UI language

// DataTables global setup
window.DataTable = DataTable;
window.$ = window.jQuery = require('jquery');
window.JSZip = JSZip;
window.pdfMake = pdfMake;

// Add jsPDF for PDF generation
window.jspdf = require('jspdf');

// Verify all libraries loaded (silent - logs removed for production)
// Uncomment for debugging:
// console.log('Vendor libraries loaded:', {
//     Uppy: !!window.Uppy,
//     UppyCore: !!window.UppyCore,
//     UppyDashboard: !!window.UppyDashboard,
//     DragDrop: !!window.UppyDragDrop,
//     ProgressBar: !!window.UppyProgressBar,
//     XHRUpload: !!window.UppyXHRUpload,
//     Choices: !!window.Choices,
//     Swal: !!window.Swal,
//     DataTable: !!window.DataTable,
//     jQuery: !!window.$,
//     JSZip: !!window.JSZip,
//     pdfMake: !!window.pdfMake
// });

// Inline Italian translations for DataTables to avoid extra network requests
window.DT_LANG_IT = {
  decimal: ",",
  thousands: ".",
  emptyTable: "Nessun dato disponibile nella tabella",
  info: "Visualizzazione da _START_ a _END_ di _TOTAL_ elementi",
  infoEmpty: "Nessun elemento disponibile",
  infoFiltered: "(filtrati da _MAX_ elementi totali)",
  lengthMenu: "Mostra _MENU_ elementi",
  loadingRecords: "Caricamento...",
  processing: "Elaborazione...",
  search: "Cerca:",
  zeroRecords: "Nessuna corrispondenza trovata",
  paginate: { first: "Prima", last: "Ultima", next: "Successiva", previous: "Precedente" },
  aria: {
    orderable: ": attiva per ordinare",
    orderableReverse: ": attiva per invertire l'ordinamento",
    orderableRemove: ": attiva per togliere l'ordinamento",
    paginate: { first: "Prima", last: "Ultima", next: "Successiva", previous: "Precedente" }
  },
  buttons: { copy: "Copia", colvis: "Visibilità colonne", excel: "Excel", pdf: "PDF", print: "Stampa", collection: "Collezione" },
  select: { rows: { _: "%d righe selezionate", 1: "1 riga selezionata" } }
};

// English translations for DataTables
window.DT_LANG_EN = {
  decimal: ".",
  thousands: ",",
  emptyTable: "No data available in table",
  info: "Showing _START_ to _END_ of _TOTAL_ entries",
  infoEmpty: "No entries available",
  infoFiltered: "(filtered from _MAX_ total entries)",
  lengthMenu: "Show _MENU_ entries",
  loadingRecords: "Loading...",
  processing: "Processing...",
  search: "Search:",
  zeroRecords: "No matching records found",
  paginate: { first: "First", last: "Last", next: "Next", previous: "Previous" },
  aria: {
    orderable: ": activate to sort",
    orderableReverse: ": activate to reverse the sorting",
    orderableRemove: ": activate to remove the sorting",
    paginate: { first: "First", last: "Last", next: "Next", previous: "Previous" }
  },
  buttons: { copy: "Copy", colvis: "Column visibility", excel: "Excel", pdf: "PDF", print: "Print", collection: "Collection" },
  select: { rows: { _: "%d rows selected", 1: "1 row selected" } }
};

// German translations for DataTables
window.DT_LANG_DE = {
  decimal: ",",
  thousands: ".",
  emptyTable: "Keine Daten in der Tabelle vorhanden",
  info: "Anzeige _START_ bis _END_ von _TOTAL_ Einträgen",
  infoEmpty: "Keine Einträge vorhanden",
  infoFiltered: "(gefiltert von _MAX_ Einträgen gesamt)",
  lengthMenu: "_MENU_ Einträge anzeigen",
  loadingRecords: "Wird geladen...",
  processing: "Bitte warten...",
  search: "Suche:",
  zeroRecords: "Keine passenden Einträge gefunden",
  paginate: { first: "Erste", last: "Letzte", next: "Nächste", previous: "Vorherige" },
  aria: {
    orderable: ": aktivieren, um zu sortieren",
    orderableReverse: ": aktivieren, um die Sortierung umzukehren",
    orderableRemove: ": aktivieren, um die Sortierung aufzuheben",
    paginate: { first: "Erste", last: "Letzte", next: "Nächste", previous: "Vorherige" }
  },
  buttons: { copy: "Kopieren", colvis: "Spalten", excel: "Excel", pdf: "PDF", print: "Drucken", collection: "Sammlung" },
  select: { rows: { _: "%d Zeilen ausgewählt", 1: "1 Zeile ausgewählt" } }
};

// French translations for DataTables
window.DT_LANG_FR = {
  decimal: ",",
  thousands: " ",
  emptyTable: "Aucune donnée disponible dans le tableau",
  info: "Affichage de _START_ à _END_ sur _TOTAL_ éléments",
  infoEmpty: "Aucun élément disponible",
  infoFiltered: "(filtrés parmi _MAX_ éléments au total)",
  lengthMenu: "Afficher _MENU_ éléments",
  loadingRecords: "Chargement...",
  processing: "Traitement...",
  search: "Rechercher :",
  zeroRecords: "Aucun élément correspondant trouvé",
  paginate: { first: "Première", last: "Dernière", next: "Suivante", previous: "Précédente" },
  aria: {
    orderable: " : activer pour trier",
    orderableReverse: " : activer pour inverser le tri",
    orderableRemove: " : activer pour supprimer le tri",
    paginate: { first: "Première", last: "Dernière", next: "Suivante", previous: "Précédente" }
  },
  buttons: { copy: "Copier", colvis: "Visibilité des colonnes", excel: "Excel", pdf: "PDF", print: "Imprimer", collection: "Collection" },
  select: { rows: { _: "%d lignes sélectionnées", 1: "1 ligne sélectionnée" } }
};

// Danish translations for DataTables
window.DT_LANG_DA = {
  decimal: ",",
  thousands: ".",
  emptyTable: "Ingen data i tabellen",
  info: "Viser _START_ til _END_ af _TOTAL_ poster",
  infoEmpty: "Ingen poster",
  infoFiltered: "(filtreret fra _MAX_ poster i alt)",
  lengthMenu: "Vis _MENU_ poster",
  loadingRecords: "Indlæser...",
  processing: "Behandler...",
  search: "Søg:",
  zeroRecords: "Ingen matchende poster fundet",
  paginate: { first: "Første", last: "Sidste", next: "Næste", previous: "Forrige" },
  aria: {
    orderable: ": aktivér for at sortere",
    orderableReverse: ": aktivér for at vende sorteringen",
    orderableRemove: ": aktivér for at fjerne sorteringen",
    paginate: { first: "Første", last: "Sidste", next: "Næste", previous: "Forrige" }
  },
  buttons: { copy: "Kopiér", colvis: "Vis kolonner", excel: "Excel", pdf: "PDF", print: "Udskriv", collection: "Samling" },
  select: { rows: { _: "%d rækker valgt", 1: "1 række valgt" } }
};

// Russian translations for DataTables (worded so that no count needs a plural form)
window.DT_LANG_RU = {
  decimal: ",",
  thousands: " ",
  emptyTable: "В таблице нет данных",
  info: "Записи с _START_ по _END_ из _TOTAL_",
  infoEmpty: "Записей нет",
  infoFiltered: "(отобрано из _MAX_)",
  lengthMenu: "Показывать по _MENU_",
  loadingRecords: "Загрузка...",
  processing: "Обработка...",
  search: "Поиск:",
  zeroRecords: "Подходящих записей не найдено",
  paginate: { first: "Первая", last: "Последняя", next: "Следующая", previous: "Предыдущая" },
  aria: {
    orderable: ": включить сортировку",
    orderableReverse: ": изменить порядок сортировки на обратный",
    orderableRemove: ": отменить сортировку",
    paginate: { first: "Первая", last: "Последняя", next: "Следующая", previous: "Предыдущая" }
  },
  buttons: { copy: "Копировать", colvis: "Видимость столбцов", excel: "Excel", pdf: "PDF", print: "Печать", collection: "Набор" },
  select: { rows: { _: "Выбрано строк: %d", 1: "Выбрана 1 строка" } }
};

// Locale-to-DataTables-language mapping (fallback: English)
window.DT_LANG = {
  'it_IT': window.DT_LANG_IT,
  'en_US': window.DT_LANG_EN,
  'de_DE': window.DT_LANG_DE,
  'fr_FR': window.DT_LANG_FR,
  'da_DK': window.DT_LANG_DA,
  'ru_RU': window.DT_LANG_RU
};
window.getDtLanguage = function() {
  return window.DT_LANG[window.i18nLocale] || window.DT_LANG_EN;
};
