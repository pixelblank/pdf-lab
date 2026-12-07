/**
 * Client REST pour PixelNode PDF Lab
 */
export const Api = {
    async listJobs() {
        const res = await fetch('/api.php?action=jobs');
        const data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'Erreur chargement historique');
        }
        return data.jobs || [];
    },

    async convertPdfs(fileList) {
        const fd = new FormData();
        for (const file of fileList) {
            fd.append('pdfs[]', file);
        }
        const res = await fetch('/api.php?action=convert', {
            method: 'POST',
            body: fd,
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'Erreur lors de la conversion du PDF');
        }
        return data;
    },

    async renderJob(jobId, options) {
        const res = await fetch('/api.php?action=render', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ job_id: jobId, options }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'Erreur lors du rendu');
        }
        return data;
    },

    async deleteJob(jobId) {
        const res = await fetch('/api.php?action=delete', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ job_id: jobId }),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'Erreur lors de la suppression');
        }
        return data.jobs || [];
    },

    buildHtmlDownloadUrl(jobId, options) {
        const params = new URLSearchParams({
            action: 'download_html',
            job_id: jobId,
            profile: options.profile,
            image_format: options.image_format,
            skip_first_image: options.skip_first_image ? '1' : '0',
            include_images: options.include_images ? '1' : '0',
            include_download_box: options.include_download_box ? '1' : '0',
            include_title: options.include_title ? '1' : '0',
            strip_headers_footers: options.strip_headers_footers ? '1' : '0',
            image_base_url: options.image_base_url || '',
            pdf_public_url: options.pdf_public_url || '',
            accent_color: options.accent_color || '#266D00',
            icon_size: String(options.icon_size || 16),
        });
        return `/api.php?${params.toString()}`;
    },

    buildZipUrl(jobId, options, includeCover = true, includeCode = true) {
        const params = new URLSearchParams({
            action: 'download_zip',
            job_id: jobId,
            profile: options.profile,
            image_format: options.image_format,
            skip_first_image: options.skip_first_image ? '1' : '0',
            include_images: options.include_images ? '1' : '0',
            include_download_box: options.include_download_box ? '1' : '0',
            include_title: options.include_title ? '1' : '0',
            strip_headers_footers: options.strip_headers_footers ? '1' : '0',
            image_base_url: options.image_base_url || '',
            pdf_public_url: options.pdf_public_url || '',
            accent_color: options.accent_color || '#266D00',
            icon_size: String(options.icon_size || 16),
            include_cover: includeCover ? '1' : '0',
            include_code: includeCode ? '1' : '0',
        });
        return `/api.php?${params.toString()}`;
    },
};
