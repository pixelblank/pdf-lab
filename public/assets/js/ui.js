/**
 * Fonctions de rendu DOM pour PixelNode PDF Lab
 */
export function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str ?? '';
    return div.innerHTML;
}

export function formatBytes(bytes) {
    const n = Number(bytes || 0);
    if (n >= 1048576) return `${(n / 1048576).toFixed(2)} Mo`;
    if (n >= 1024) return `${(n / 1024).toFixed(1)} Ko`;
    return `${n} o`;
}

export function showToast(msg, isError = false) {
    const el = document.getElementById('toast');
    if (!el) return;
    el.textContent = msg;
    el.className = `fixed bottom-5 right-5 z-50 px-4 py-3 rounded-2xl text-white text-xs font-bold shadow-xl transition ${
        isError ? 'bg-rose-600' : 'bg-gray-900'
    }`;
    el.classList.remove('hidden');
    clearTimeout(el._timer);
    el._timer = setTimeout(() => el.classList.add('hidden'), 3200);
}

export function renderJobsList(jobs, activeJobId, onSelect, onDelete) {
    const container = document.getElementById('jobs-list');
    const countEl = document.getElementById('jobs-count');
    if (countEl) countEl.textContent = String(jobs.length);

    if (!jobs.length) {
        container.innerHTML = `
            <div class="p-4 rounded-xl bg-gray-50 border border-dashed border-gray-200 text-center text-xs text-gray-400">
                Aucun PDF converti pour l'instant. Déposez vos fichiers ci-dessus.
            </div>
        `;
        return;
    }

    container.innerHTML = jobs.map((job) => {
        const isActive = job.job_id === activeJobId;
        return `
            <div class="group flex items-center gap-2.5 p-2.5 rounded-xl border transition ${
                isActive
                    ? 'bg-emerald-50 border-[#266D00] shadow-xs'
                    : 'bg-white border-gray-200 hover:border-gray-300 hover:bg-gray-50'
            }">
                <button type="button" data-select-job="${escapeHtml(job.job_id)}" class="flex-1 min-w-0 flex items-center gap-2.5 text-left cursor-pointer">
                    ${job.cover_url
                        ? `<img src="${escapeHtml(job.cover_url)}" alt="" class="w-10 h-12 rounded-lg object-cover border border-gray-200 shrink-0 bg-white">`
                        : `<div class="w-10 h-12 rounded-lg bg-gray-100 border border-gray-200 flex items-center justify-center text-base shrink-0">📄</div>`
                    }
                    <div class="min-w-0 flex-1">
                        <div class="text-xs font-bold text-gray-900 truncate" title="${escapeHtml(job.title)}">${escapeHtml(job.title)}</div>
                        <div class="text-[10px] font-mono text-gray-400 truncate">${escapeHtml(job.original_filename)}</div>
                        <div class="flex items-center gap-1.5 mt-0.5 text-[10px] font-semibold text-gray-500">
                            <span>${job.page_count} p.</span>
                            <span>•</span>
                            <span>${job.word_count} mots</span>
                            <span>•</span>
                            <span>🖼️ ${job.image_count}</span>
                        </div>
                    </div>
                </button>
                <button
                    type="button"
                    data-delete-job="${escapeHtml(job.job_id)}"
                    class="opacity-50 group-hover:opacity-100 p-1.5 rounded-lg text-gray-400 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer"
                    title="Supprimer ce document"
                >
                    ✕
                </button>
            </div>
        `;
    }).join('');

    container.querySelectorAll('[data-select-job]').forEach((btn) => {
        btn.addEventListener('click', () => onSelect(btn.dataset.selectJob));
    });
    container.querySelectorAll('[data-delete-job]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            onDelete(btn.dataset.deleteJob);
        });
    });
}

export function renderAssetsGallery(ast, options) {
    const container = document.getElementById('assets-gallery');
    const countBadge = document.getElementById('assets-count');
    if (!ast) {
        if (countBadge) countBadge.textContent = '0';
        container.innerHTML = `<div class="text-xs text-gray-400 italic">Aucun document sélectionné.</div>`;
        return;
    }

    const useWebp = options.image_format === 'webp';
    const images = ast.images || [];
    const totalAssets = images.length + (ast.cover ? 1 : 0);
    if (countBadge) countBadge.textContent = String(totalAssets);

    let html = '';

    // 1. Couverture Page 1
    if (ast.cover) {
        const covFile = useWebp ? ast.cover.webp_filename : ast.cover.original_filename;
        const covUrl = useWebp ? ast.cover.webp_url : ast.cover.original_url;
        const covBytes = useWebp ? ast.cover.webp_bytes : ast.cover.original_bytes;
        html += `
            <div class="p-2.5 rounded-xl bg-amber-50/70 border border-amber-200 flex items-center gap-3">
                <img src="${escapeHtml(covUrl)}" alt="Couverture Page 1" class="w-12 h-16 rounded-lg object-cover border border-amber-300 bg-white shrink-0">
                <div class="min-w-0 flex-1">
                    <span class="inline-block px-1.5 py-0.5 rounded bg-amber-200/80 text-amber-950 text-[9px] font-extrabold uppercase tracking-wider">Image à la une (Page 1)</span>
                    <div class="text-[11px] font-mono font-bold text-gray-800 truncate mt-0.5" title="${escapeHtml(covFile)}">${escapeHtml(covFile)}</div>
                    <div class="text-[10px] text-gray-500">${ast.cover.width}×${ast.cover.height} px • ${formatBytes(covBytes)}</div>
                </div>
                <a href="${escapeHtml(covUrl)}" download="${escapeHtml(covFile)}" class="px-2.5 py-1.5 rounded-lg bg-white hover:bg-amber-100 border border-amber-300 text-[11px] font-bold text-amber-900 shrink-0" title="Télécharger cette couverture">
                    ↓
                </a>
            </div>
        `;
    }

    // 2. Images intégrées extraites
    if (images.length === 0) {
        html += `<div class="text-xs text-gray-400 italic mt-2">Aucune image intégrée détectée dans ce PDF.</div>`;
    } else {
        html += `<div class="grid grid-cols-1 gap-2 mt-2">` + images.map((img, idx) => {
            const file = useWebp ? img.webp_filename : img.original_filename;
            const url = useWebp ? img.webp_url : img.original_url;
            const bytes = useWebp ? img.webp_bytes : img.original_bytes;
            const isSkipped = options.skip_first_image && idx === 0;
            return `
                <div class="p-2 rounded-xl border ${isSkipped ? 'bg-gray-50 border-gray-200 opacity-50' : 'bg-white border-gray-200'} flex items-center gap-2.5">
                    <img src="${escapeHtml(url)}" alt="" class="w-12 h-10 rounded-lg object-cover border border-gray-200 bg-gray-50 shrink-0">
                    <div class="min-w-0 flex-1">
                        <div class="text-[11px] font-mono font-bold text-gray-800 truncate" title="${escapeHtml(file)}">${escapeHtml(file)}</div>
                        <div class="text-[10px] text-gray-500">
                            Page ${img.page} • ${img.natural_width}×${img.natural_height} • ${formatBytes(bytes)}
                            ${isSkipped ? ' <span class="text-amber-700 font-bold">(ignorée)</span>' : ''}
                        </div>
                    </div>
                    <a href="${escapeHtml(url)}" download="${escapeHtml(file)}" class="px-2 py-1 rounded-lg bg-gray-100 hover:bg-gray-200 text-[11px] font-bold text-gray-700 shrink-0" title="Télécharger cette image">
                        ↓
                    </a>
                </div>
            `;
        }).join('') + `</div>`;
    }

    container.innerHTML = html;
}
