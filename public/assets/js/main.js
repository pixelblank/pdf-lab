import { Api } from './api.js';
import { escapeHtml, formatBytes, renderAssetsGallery, renderJobsList, showToast } from './ui.js';

const AppState = {
    jobs: [],
    activeJobId: null,
    activeAst: null,
    activeRender: null,
    isCodeEdited: false,
    viewMode: 'split', // 'preview' | 'code' | 'split'
    options: {
        profile: 'wordpress', // 'wordpress' | 'newsletter' | 'markdown'
        include_images: true,
        skip_first_image: false,
        image_format: 'original', // 'original' | 'webp'
        image_base_url: '',
        include_download_box: true,
        pdf_public_url: '',
        accent_color: '#266D00',
        strip_headers_footers: true,
        include_title: false,
        lock_styles: true,
        icon_size: 16,
    },
};

let renderDebounceTimer = null;
let livePreviewTimer = null;

async function init() {
    bindEvents();
    try {
        AppState.jobs = await Api.listJobs();
        renderSidebarJobs();
        if (AppState.jobs.length > 0) {
            await selectJob(AppState.jobs[0].job_id);
        } else {
            updateWorkspaceEmptyState();
        }
    } catch (err) {
        showToast(err.message, true);
    }
}

function bindEvents() {
    // 1. Dropzone & File Input
    const dropzone = document.getElementById('pdf-dropzone');
    const fileInput = document.getElementById('pdf-file-input');

    dropzone.addEventListener('click', () => fileInput.click());
    fileInput.addEventListener('change', (e) => {
        if (e.target.files?.length) {
            handleUpload(e.target.files);
            fileInput.value = '';
        }
    });

    dropzone.addEventListener('dragover', (e) => {
        e.preventDefault();
        dropzone.classList.add('is-dragover');
    });
    dropzone.addEventListener('dragleave', () => {
        dropzone.classList.remove('is-dragover');
    });
    dropzone.addEventListener('drop', (e) => {
        e.preventDefault();
        dropzone.classList.remove('is-dragover');
        if (e.dataTransfer?.files?.length) {
            handleUpload(e.dataTransfer.files);
        }
    });

    // 2. Sélecteur de profil (WordPress / Newsletter / Markdown)
    document.querySelectorAll('[data-profile]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const p = btn.dataset.profile;
            AppState.options.profile = p;

            // Préréglages ergonomiques adaptés au profil choisi
            if (p === 'wordpress') {
                AppState.options.include_download_box = true;
                AppState.options.include_title = false;
            } else if (p === 'newsletter') {
                AppState.options.include_download_box = false;
                AppState.options.include_title = true;
            } else if (p === 'markdown') {
                AppState.options.include_download_box = true;
                AppState.options.include_title = true;
            }

            syncOptionsToControls();
            updateProfileButtons();
            scheduleRender();
        });
    });

    // 3. Mode d'affichage de la scène (Aperçu / Code / Split)
    document.querySelectorAll('[data-view-mode]').forEach((btn) => {
        btn.addEventListener('click', () => {
            AppState.viewMode = btn.dataset.viewMode;
            updateViewModeLayout();
        });
    });

    // 4. Contrôles d'options en temps réel
    const bindToggle = (id, key) => {
        const el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('change', () => {
            AppState.options[key] = el.checked;
            if (AppState.activeAst) {
                renderAssetsGallery(AppState.activeAst, AppState.options);
            }
            scheduleRender();
        });
    };

    bindToggle('opt-include-images', 'include_images');
    bindToggle('opt-skip-first-image', 'skip_first_image');
    bindToggle('opt-include-title', 'include_title');
    bindToggle('opt-include-download-box', 'include_download_box');
    bindToggle('opt-lock-styles', 'lock_styles');
    bindToggle('opt-strip-headers', 'strip_headers_footers');

    const imgFmtEl = document.getElementById('opt-image-format');
    imgFmtEl.addEventListener('change', () => {
        AppState.options.image_format = imgFmtEl.value;
        if (AppState.activeAst) {
            renderAssetsGallery(AppState.activeAst, AppState.options);
        }
        scheduleRender();
    });

    const accentEl = document.getElementById('opt-accent-color');
    accentEl.addEventListener('input', () => {
        AppState.options.accent_color = accentEl.value;
        scheduleRender(120);
    });

    const iconSizeEl = document.getElementById('opt-icon-size');
    const iconSizeLabel = document.getElementById('opt-icon-size-label');
    if (iconSizeEl) {
        iconSizeEl.addEventListener('input', () => {
            AppState.options.icon_size = Number(iconSizeEl.value) || 16;
            if (iconSizeLabel) iconSizeLabel.textContent = `${AppState.options.icon_size}px`;
            scheduleRender(80);
        });
    }

    const baseUrlEl = document.getElementById('opt-image-base-url');
    baseUrlEl.addEventListener('input', () => {
        AppState.options.image_base_url = baseUrlEl.value.trim();
        scheduleRender(180);
    });

    const pdfUrlEl = document.getElementById('opt-pdf-public-url');
    pdfUrlEl.addEventListener('input', () => {
        AppState.options.pdf_public_url = pdfUrlEl.value.trim();
        scheduleRender(180);
    });

    // Bouton raccourci pré-remplissage chemin WordPress du mois en cours
    document.getElementById('btn-preset-wp-url').addEventListener('click', () => {
        const now = new Date();
        const ym = `${now.getFullYear()}/${String(now.getMonth() + 1).padStart(2, '0')}`;
        const preset = `/wp-content/uploads/${ym}`;
        baseUrlEl.value = preset;
        AppState.options.image_base_url = preset;
        if (AppState.activeAst) {
            const pdfPreset = `${preset}/${AppState.activeAst.pdf_filename}`;
            pdfUrlEl.value = pdfPreset;
            AppState.options.pdf_public_url = pdfPreset;
        }
        scheduleRender(50);
        showToast(`Préfixe WordPress appliqué (${preset})`);
    });

    // 5. Édition en direct du code source ➔ mise à jour instantanée de l'aperçu visuel + touche Tab (2 espaces)
    const codeTextarea = document.getElementById('code-textarea');
    if (codeTextarea) {
        codeTextarea.addEventListener('input', () => {
            setCodeEditedFlag(true);
            clearTimeout(livePreviewTimer);
            livePreviewTimer = setTimeout(() => {
                syncCodeToLivePreview(codeTextarea.value);
            }, 100);
        });

        codeTextarea.addEventListener('keydown', (e) => {
            if (e.key !== 'Tab') return;
            e.preventDefault();
            const start = codeTextarea.selectionStart;
            const end = codeTextarea.selectionEnd;
            const val = codeTextarea.value;
            if (e.shiftKey) {
                const lineStart = val.lastIndexOf('\n', start - 1) + 1;
                if (val.slice(lineStart, lineStart + 2) === '  ') {
                    codeTextarea.value = val.slice(0, lineStart) + val.slice(lineStart + 2);
                    codeTextarea.selectionStart = Math.max(lineStart, start - 2);
                    codeTextarea.selectionEnd = Math.max(lineStart, end - 2);
                    codeTextarea.dispatchEvent(new Event('input'));
                }
            } else {
                codeTextarea.value = val.slice(0, start) + '  ' + val.slice(end);
                codeTextarea.selectionStart = codeTextarea.selectionEnd = start + 2;
                codeTextarea.dispatchEvent(new Event('input'));
            }
        });
    }

    const formatCodeBtn = document.getElementById('btn-format-code');
    if (formatCodeBtn && codeTextarea) {
        formatCodeBtn.addEventListener('click', () => {
            if (AppState.options.profile === 'markdown') {
                showToast('L\'indentation HTML ne s\'applique pas au Markdown.');
                return;
            }
            codeTextarea.value = prettyIndentHtmlClient(codeTextarea.value);
            syncCodeToLivePreview(codeTextarea.value);
            showToast('✨ Code HTML ré-indenté (2 espaces) !');
        });
    }

    const resetCodeBtn = document.getElementById('btn-reset-code');
    if (resetCodeBtn) {
        resetCodeBtn.addEventListener('click', () => {
            if (!AppState.activeRender) return;
            setCodeEditedFlag(false);
            document.getElementById('code-textarea').value = AppState.activeRender.code || '';
            document.getElementById('preview-stage').innerHTML = AppState.activeRender.preview_html || '';
            showToast('↩️ Code réinitialisé depuis l\'analyse du PDF.');
        });
    }

    // 6. Actions de copie & export
    document.getElementById('btn-copy-code').addEventListener('click', copySourceCode);
    document.getElementById('btn-copy-rich').addEventListener('click', copyRichText);
    document.getElementById('btn-copy-title').addEventListener('click', async () => {
        if (!AppState.activeAst?.title) return;
        await navigator.clipboard.writeText(AppState.activeAst.title);
        showToast('📋 Titre copié dans le presse-papiers !');
    });
    document.getElementById('btn-download-code').addEventListener('click', downloadCodeFile);
    document.getElementById('btn-download-zip').addEventListener('click', () => {
        if (!AppState.activeJobId) {
            showToast('Sélectionnez d\'abord un PDF.', true);
            return;
        }
        const url = Api.buildZipUrl(AppState.activeJobId, AppState.options, true, true);
        window.location.href = url;
        showToast('📦 Téléchargement de l\'archive ZIP (images + couverture + code)...');
    });

    syncOptionsToControls();
    updateProfileButtons();
    updateViewModeLayout();
}

async function handleUpload(fileList) {
    const statusEl = document.getElementById('upload-status');
    statusEl.classList.remove('hidden');
    statusEl.textContent = `⏳ Analyse Poppler de ${fileList.length} PDF(s) en cours...`;

    try {
        const res = await Api.convertPdfs(fileList);
        AppState.jobs = res.jobs || [];
        renderSidebarJobs();

        const first = res.converted?.[res.converted.length - 1];
        if (first?.ast?.job_id) {
            AppState.activeJobId = first.ast.job_id;
            AppState.activeAst = first.ast;
            // Re-rendu immédiat avec les options actuellement sélectionnées par l'utilisateur
            await executeRender();
            renderSidebarJobs();
            showToast(`✅ ${res.converted.length} PDF(s) converti(s) avec succès !`);
        }
    } catch (err) {
        showToast(err.message, true);
    } finally {
        statusEl.classList.add('hidden');
    }
}

async function selectJob(jobId) {
    AppState.activeJobId = jobId;
    renderSidebarJobs();
    await executeRender();
}

async function deleteJob(jobId) {
    if (!confirm('Supprimer ce PDF converti et ses images extraites ?')) return;
    try {
        AppState.jobs = await Api.deleteJob(jobId);
        if (AppState.activeJobId === jobId) {
            AppState.activeJobId = AppState.jobs[0]?.job_id || null;
            AppState.activeAst = null;
            AppState.activeRender = null;
        }
        renderSidebarJobs();
        if (AppState.activeJobId) {
            await executeRender();
        } else {
            updateWorkspaceEmptyState();
        }
        showToast('🗑️ Document supprimé.');
    } catch (err) {
        showToast(err.message, true);
    }
}

function scheduleRender(delayMs = 40) {
    clearTimeout(renderDebounceTimer);
    renderDebounceTimer = setTimeout(() => {
        if (AppState.activeJobId) {
            executeRender();
        }
    }, delayMs);
}

async function executeRender() {
    if (!AppState.activeJobId) return;
    try {
        const res = await Api.renderJob(AppState.activeJobId, AppState.options);
        AppState.activeAst = res.ast;
        AppState.activeRender = res.render;
        renderWorkspace();
    } catch (err) {
        showToast(err.message, true);
    }
}

function renderSidebarJobs() {
    renderJobsList(AppState.jobs, AppState.activeJobId, selectJob, deleteJob);
}

function syncOptionsToControls() {
    document.getElementById('opt-include-images').checked = AppState.options.include_images;
    document.getElementById('opt-skip-first-image').checked = AppState.options.skip_first_image;
    document.getElementById('opt-include-title').checked = AppState.options.include_title;
    document.getElementById('opt-include-download-box').checked = AppState.options.include_download_box;
    document.getElementById('opt-lock-styles').checked = AppState.options.lock_styles;
    document.getElementById('opt-strip-headers').checked = AppState.options.strip_headers_footers;
    document.getElementById('opt-image-format').value = AppState.options.image_format;
    document.getElementById('opt-accent-color').value = AppState.options.accent_color;
    const iconSizeEl = document.getElementById('opt-icon-size');
    const iconSizeLabel = document.getElementById('opt-icon-size-label');
    if (iconSizeEl) iconSizeEl.value = String(AppState.options.icon_size);
    if (iconSizeLabel) iconSizeLabel.textContent = `${AppState.options.icon_size}px`;
    document.getElementById('opt-image-base-url').value = AppState.options.image_base_url;
    document.getElementById('opt-pdf-public-url').value = AppState.options.pdf_public_url;
}

function updateProfileButtons() {
    document.querySelectorAll('[data-profile]').forEach((btn) => {
        const active = btn.dataset.profile === AppState.options.profile;
        btn.className = `px-3.5 py-1.5 rounded-lg text-xs font-headline font-bold transition cursor-pointer ${
            active
                ? 'bg-white text-gray-900 shadow-xs'
                : 'text-gray-600 hover:text-gray-900'
        }`;
    });

    const codeLabel = document.getElementById('code-pane-label');
    if (codeLabel) {
        codeLabel.textContent = AppState.options.profile === 'markdown'
            ? 'Code Markdown (.md)'
            : AppState.options.profile === 'newsletter'
                ? 'Code HTML Email (styles inline)'
                : 'Code HTML WordPress / Web';
    }
}

function updateViewModeLayout() {
    const previewPane = document.getElementById('pane-preview');
    const codePane = document.getElementById('pane-code');

    document.querySelectorAll('[data-view-mode]').forEach((btn) => {
        const active = btn.dataset.viewMode === AppState.viewMode;
        btn.className = `px-2.5 py-1 rounded-lg text-xs font-bold transition cursor-pointer ${
            active ? 'bg-gray-900 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
        }`;
    });

    if (AppState.viewMode === 'preview') {
        previewPane.classList.remove('hidden');
        codePane.classList.add('hidden');
    } else if (AppState.viewMode === 'code') {
        previewPane.classList.add('hidden');
        codePane.classList.remove('hidden');
    } else {
        previewPane.classList.remove('hidden');
        codePane.classList.remove('hidden');
    }
}

function updateWorkspaceEmptyState() {
    document.getElementById('workspace-empty').classList.remove('hidden');
    document.getElementById('workspace-active').classList.add('hidden');
    renderAssetsGallery(null, AppState.options);
}

function renderWorkspace() {
    const ast = AppState.activeAst;
    const render = AppState.activeRender;
    if (!ast || !render) {
        updateWorkspaceEmptyState();
        return;
    }

    document.getElementById('workspace-empty').classList.add('hidden');
    document.getElementById('workspace-active').classList.remove('hidden');

    document.getElementById('doc-title-display').textContent = ast.title;
    document.getElementById('doc-meta-pills').innerHTML = `
        <span class="px-2 py-0.5 rounded-md bg-gray-100 text-gray-700 font-bold">${ast.page_count} page(s)</span>
        <span class="px-2 py-0.5 rounded-md bg-gray-100 text-gray-700 font-bold">${ast.word_count} mots</span>
        <span class="px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-800 border border-emerald-200 font-bold">🖼️ ${(ast.images || []).length} image(s)</span>
        <span class="px-2 py-0.5 rounded-md bg-gray-100 text-gray-500 font-mono">${escapeHtml(formatBytes(ast.pdf_bytes))}</span>
        <a href="${escapeHtml(ast.pdf_url)}" target="_blank" class="px-2 py-0.5 rounded-md bg-sky-50 hover:bg-sky-100 text-sky-800 border border-sky-200 font-bold">PDF original ↗</a>
    `;

    setCodeEditedFlag(false);
    document.getElementById('preview-stage').innerHTML = render.preview_html || '<p class="italic text-gray-400">Aucun texte détecté dans ce PDF.</p>';
    document.getElementById('code-textarea').value = render.code || '';

    renderAssetsGallery(ast, AppState.options);
}

function setCodeEditedFlag(edited) {
    AppState.isCodeEdited = edited;
    const badge = document.getElementById('code-edited-badge');
    const resetBtn = document.getElementById('btn-reset-code');
    if (badge) badge.classList.toggle('hidden', !edited);
    if (resetBtn) resetBtn.classList.toggle('hidden', !edited);
}

/**
 * Met à jour l'aperçu visuel en direct à partir du code édité manuellement.
 * Remappe temporairement les éventuelles URLs distantes (`image_base_url`) vers `/jobs/.../images/` pour garder les images visibles.
 */
function syncCodeToLivePreview(rawCode) {
    const stage = document.getElementById('preview-stage');
    if (!stage) return;

    if (AppState.options.profile === 'markdown') {
        stage.innerHTML = simpleMarkdownToHtml(rawCode);
        return;
    }

    let previewHtml = rawCode;
    const baseUrl = (AppState.options.image_base_url || '').replace(/\/+$/, '');
    const jobId = AppState.activeJobId;

    if (baseUrl && jobId) {
        const escapedBase = baseUrl.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const re = new RegExp(`src=["']${escapedBase}/([^"']+)["']`, 'gi');
        previewHtml = previewHtml.replace(re, `src="/jobs/${jobId}/images/$1"`);
    }

    // Retirer d'éventuelles balises <script> par sécurité dans la prévisualisation
    previewHtml = previewHtml.replace(/<script\b[^<]*(?:(?!<\/script>)<[^<]*)*<\/script>/gi, '');
    stage.innerHTML = previewHtml || '<p class="italic text-gray-400">Code vide.</p>';
}

function prettyIndentHtmlClient(html) {
    const containers = 'div|figure|table|thead|tbody|tfoot|tr|ul|ol|section|article';
    const leafBlocks = 'h1|h2|h3|h4|h5|h6|p|li|th|td';
    let s = (html || '').replace(/\r\n?/g, '\n').trim();
    s = s.replace(new RegExp(`(<(?:${containers})\\b[^>]*>)`, 'gi'), '\n$1\n');
    s = s.replace(new RegExp(`(<\\/(?:${containers})>)`, 'gi'), '\n$1\n');
    s = s.replace(new RegExp(`(<(?:${leafBlocks})\\b[^>]*>)`, 'gi'), '\n$1');
    s = s.replace(new RegExp(`(<\\/(?:${leafBlocks})>)`, 'gi'), '$1\n');

    const openRe = new RegExp(`^<(?:${containers})\\b[^>]*>$`, 'i');
    const closeInlineRe = new RegExp(`<\\/(?:${containers})>$`, 'i');
    const closeRe = new RegExp(`^<\\/(?:${containers})>$`, 'i');

    let indent = 0;
    const out = [];
    for (const raw of s.split('\n')) {
        const line = raw.trim();
        if (!line) continue;
        const isClosing = closeRe.test(line);
        const isOpening = openRe.test(line) && !closeInlineRe.test(line);
        if (isClosing) indent = Math.max(0, indent - 1);
        out.push('  '.repeat(indent) + line);
        if (isOpening) indent++;
    }
    return out.join('\n');
}

function simpleMarkdownToHtml(md) {
    const lines = (md || '').split('\n');
    const out = [];
    let inList = false;
    const flushList = () => {
        if (inList) {
            out.push('</ul>');
            inList = false;
        }
    };
    const inline = (s) => escapeHtml(s)
        .replace(/!\[([^\]]*)\]\(([^)]+)\)/g, '<figure><img src="$2" alt="$1"></figure>')
        .replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<a href="$2" target="_blank">$1</a>')
        .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
        .replace(/\*([^*]+)\*/g, '<em>$1</em>');

    for (const line of lines) {
        const trimmed = line.trim();
        if (!trimmed) {
            flushList();
            continue;
        }
        if (trimmed.startsWith('### ')) {
            flushList();
            out.push(`<h3>${inline(trimmed.slice(4))}</h3>`);
        } else if (trimmed.startsWith('## ')) {
            flushList();
            out.push(`<h2>${inline(trimmed.slice(3))}</h2>`);
        } else if (trimmed.startsWith('- ')) {
            if (!inList) {
                out.push('<ul>');
                inList = true;
            }
            out.push(`<li>${inline(trimmed.slice(2))}</li>`);
        } else {
            flushList();
            out.push(`<p>${inline(trimmed)}</p>`);
        }
    }
    flushList();
    return out.join('\n');
}

async function copySourceCode() {
    const code = document.getElementById('code-textarea')?.value || '';
    if (!code) {
        showToast('Aucun code à copier.', true);
        return;
    }
    await navigator.clipboard.writeText(code);
    const label = AppState.options.profile === 'markdown' ? 'Markdown' : 'HTML';
    showToast(`📋 Code ${label} copié ! Prêt à coller dans WordPress / Brevo.`);
}

async function copyRichText() {
    const html = document.getElementById('code-textarea')?.value || AppState.activeRender?.code || '';
    if (!html) {
        showToast('Aucun contenu à copier.', true);
        return;
    }
    try {
        if (window.ClipboardItem && navigator.clipboard?.write) {
            const plain = document.getElementById('preview-stage')?.innerText || '';
            const item = new ClipboardItem({
                'text/html': new Blob([html], { type: 'text/html' }),
                'text/plain': new Blob([plain], { type: 'text/plain' }),
            });
            await navigator.clipboard.write([item]);
            showToast('✨ Texte mis en forme copié ! Collez directement dans l\'éditeur visuel.');
        } else {
            await navigator.clipboard.writeText(html);
            showToast('📋 HTML copié dans le presse-papiers.');
        }
    } catch {
        await navigator.clipboard.writeText(html);
        showToast('📋 Code HTML copié (fallback).');
    }
}

function downloadCodeFile() {
    if (!AppState.activeJobId || !AppState.activeAst) {
        showToast('Sélectionnez d\'abord un PDF.', true);
        return;
    }

    const editedCode = document.getElementById('code-textarea')?.value || '';

    // En mode Markdown modifié, téléchargement direct en Blob
    if (AppState.options.profile === 'markdown') {
        const blob = new Blob([editedCode], { type: 'text/markdown;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = `${AppState.activeAst.slug}.md`;
        a.click();
        URL.revokeObjectURL(a.href);
        showToast('📝 Téléchargement du fichier Markdown (.md)...');
        return;
    }

    // Si le code HTML a été modifié manuellement, on le poste vers download_html pour l'envelopper avec le CSS + Base64
    if (AppState.isCodeEdited && editedCode.trim() !== '') {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = Api.buildHtmlDownloadUrl(AppState.activeJobId, AppState.options);
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'custom_html';
        input.value = editedCode;
        form.appendChild(input);
        document.body.appendChild(form);
        form.submit();
        form.remove();
        showToast('🌐 Téléchargement de la page HTML5 autonome (avec vos retouches en direct)...');
        return;
    }

    const url = Api.buildHtmlDownloadUrl(AppState.activeJobId, AppState.options);
    window.location.href = url;
    showToast('🌐 Téléchargement de la page HTML5 autonome (CSS + images intégrées)...');
}

init();
