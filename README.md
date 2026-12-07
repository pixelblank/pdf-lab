# 📄 PixelNode PDF Lab

Outil autonome d'atelier pour convertir des documents PDF en **HTML Web / WordPress**, **Newsletter Email (styles inline)** ou **Markdown**, avec aperçu en direct et export de médias prêts à l'emploi.

## Fonctionnalités clés
- **Extraction structurelle haute-fidélité** (`poppler-utils` : `pdftohtml -xml`, `pdftoppm`, `pdfinfo`) :
  - Hiérarchie des titres (`<h2>`, `<h3>`), fusion des grands titres multi-lignes, listes à puces (`<ul>/<li>`), gras/italique, liens cliquables et recollage intelligent des phrases coupées entre deux pages.
  - Suppression automatique des numéros de page et des en-têtes / pieds de page répétitifs.
- **Tableaux & Icônes couleur Word** :
  - Détection et reconstruction automatique de vrais tableaux HTML (`<table>`, `<thead>`, `<tbody>`, `<tr>`, `<td>`) et Markdown GFM.
  - Extraction en PNG transparent 2× Retina des icônes/emojis couleur (`SegoeUIEmoji`, etc.) avec classe CSS `.pdflab-icon` et curseur de taille en direct.
- **Médias optimisés** :
  - Extraction de toutes les photos intégrées renommées avec le slug du PDF (zéro collision dans WordPress) en **Original + WebP** + capture de la **Couverture Page 1**.
  - Réécriture à la volée des URLs d'images (préfixe WordPress / OVH) et export en archive **ZIP** (`📦 ZIP Images`).
- **Studio interactif** :
  - 3 profils de sortie (`WordPress / Web` avec mode blindé anti-thème & anti-`wpautop`, `Newsletter / Email`, `Markdown`).
  - Édition du code source indenté (2 espaces, `Tab`/`Shift+Tab`, bouton `✨ Indenter`) avec **synchronisation en direct vers l'aperçu visuel**.
  - Export en **page HTML5 autonome** (`↓ .html autonome` avec CSS + images embarquées en Base64).

## Architecture
- `Dockerfile` & `docker-compose.yml` : conteneur `php:8.4-apache` + `poppler-utils` + `GD/WebP` + `ZipArchive` (DocumentRoot isolé sur `public/`).
- `src/PdfParser.php`, `src/PdfIconExtractor.php`, `src/PdfTableDetector.php`, `src/HtmlRenderer.php`, `src/ZipExporter.php`, `src/JobStore.php`.
- `public/index.html`, `public/api.php`, `public/assets/js/{api,ui,main}.js`.

## Démarrage Docker
```bash
docker compose up -d --build
```
Accès local par défaut : `http://localhost:8098` (port configurable via `PDF_LAB_PORT`).
Pour un déploiement derrière un reverse-proxy (Traefik, Nginx, Caddy), ajoutez simplement vos labels dans un fichier local `docker-compose.override.yml` (ignoré par Git).
