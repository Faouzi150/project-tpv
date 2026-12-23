/**
 * Transport SaaS — Script global (ES6+ natif, sans framework).
 * Compatible CSP strict (script-src 'self', aucun script ni attribut inline).
 *
 * Phase 1 :
 *  - Protection contre la double soumission + indicateur de chargement.
 *  - Affichage / masquage des champs mot de passe.
 *  - Validation en temps réel (complément strict de la validation PHP serveur).
 */
(() => {
    'use strict';

    /**
     * Messages d'erreur en français pour l'API Constraint Validation.
     * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} field
     * @returns {string}
     */
    function getValidationMessage(field) {
        const v = field.validity;
        if (!v || v.valid) return '';
        if (v.valueMissing) return 'Ce champ est obligatoire.';
        if (v.typeMismatch) {
            if (field.type === 'email') return 'Veuillez saisir une adresse email valide.';
            if (field.type === 'url') return 'Veuillez saisir une URL valide.';
            return 'Le format saisi est invalide.';
        }
        if (v.tooShort) {
            return `Ce champ doit contenir au moins ${field.minLength} caractères.`;
        }
        if (v.tooLong) {
            return `Ce champ ne doit pas dépasser ${field.maxLength} caractères.`;
        }
        if (v.rangeUnderflow) {
            return `La valeur doit être supérieure ou égale à ${field.min}.`;
        }
        if (v.rangeOverflow) {
            return `La valeur doit être inférieure ou égale à ${field.max}.`;
        }
        if (v.stepMismatch) {
            return 'Veuillez saisir une valeur valide.';
        }
        if (v.patternMismatch) {
            return field.title || 'Le format saisi ne correspond pas au format attendu.';
        }
        return field.validationMessage || 'Valeur invalide.';
    }

    /**
     * Affiche ou masque le message d'erreur client d'un champ.
     * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} field
     */
    function updateFieldValidation(field) {
        if (field.type === 'hidden' || field.disabled || field.readOnly) return;

        const message = getValidationMessage(field);
        const container = field.closest('.ds-input-group') || field.closest('label') || field.parentElement;
        if (!container) return;

        let errorEl = container.querySelector(':scope > .js-field-error');
        if (message) {
            field.setAttribute('aria-invalid', 'true');
            if (!errorEl) {
                errorEl = document.createElement('span');
                errorEl.className = 'js-field-error';
                errorEl.setAttribute('role', 'alert');
                container.appendChild(errorEl);
            }
            errorEl.textContent = message;
        } else {
            field.removeAttribute('aria-invalid');
            if (errorEl) errorEl.remove();
        }
    }

    /**
     * 1. Protection contre la double soumission + indicateur de chargement.
     */
    function initFormSubmissionGuard() {
        document.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', (event) => {
                // Ne pas bloquer si déjà soumis
                if (form.dataset.jsSubmitting === '1') {
                    event.preventDefault();
                    return;
                }

                // Validation temps réel avant envoi
                const fields = form.querySelectorAll('input, select, textarea');
                let firstInvalid = null;
                fields.forEach((field) => {
                    if (typeof field.checkValidity === 'function' && !field.checkValidity()) {
                        updateFieldValidation(field);
                        if (!firstInvalid) firstInvalid = field;
                    }
                });
                if (firstInvalid) {
                    event.preventDefault();
                    firstInvalid.focus();
                    return;
                }

                // Anti double-soumission uniquement sur les formulaires POST/non-GET
                const method = (form.getAttribute('method') || 'get').toLowerCase();
                if (method !== 'get') {
                    form.dataset.jsSubmitting = '1';
                    const submitButtons = form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');
                    submitButtons.forEach((btn) => {
                        if (btn.disabled) return;
                        btn.dataset.jsOriginalText = btn.tagName === 'INPUT' ? btn.value : btn.innerHTML;
                        btn.disabled = true;
                        btn.classList.add('js-btn-loading');
                        btn.setAttribute('aria-busy', 'true');
                        if (btn.tagName === 'BUTTON') {
                            const spinner = document.createElement('span');
                            spinner.className = 'js-spinner';
                            spinner.setAttribute('aria-hidden', 'true');
                            btn.prepend(spinner);
                        }
                    });
                }
            });
        });

        // Restaurer les boutons si l'utilisateur revient avec le bouton Précédent (bfcache)
        window.addEventListener('pageshow', () => {
            document.querySelectorAll('form[data-js-submitting="1"]').forEach((form) => {
                delete form.dataset.jsSubmitting;
                form.querySelectorAll('.js-btn-loading').forEach((btn) => {
                    btn.disabled = false;
                    btn.classList.remove('js-btn-loading');
                    btn.removeAttribute('aria-busy');
                    if (btn.dataset.jsOriginalText !== undefined) {
                        if (btn.tagName === 'INPUT') {
                            btn.value = btn.dataset.jsOriginalText;
                        } else {
                            btn.innerHTML = btn.dataset.jsOriginalText;
                        }
                        delete btn.dataset.jsOriginalText;
                    }
                });
            });
        });
    }

    /**
     * Icônes SVG Lucide (eye / eye-off), 100 % locales et compatibles CSP.
     */
    const ICON_EYE = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>';
    const ICON_EYE_OFF = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49"/><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242"/><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143"/><path d="m2 2 20 20"/></svg>';

    /**
     * 2. Bouton afficher / masquer (icônes Lucide eye / eye-off) pour tous les champs mot de passe.
     */
    function initPasswordToggles() {
        document.querySelectorAll('input[type="password"]').forEach((input) => {
            if (input.dataset.jsPasswordInit === '1') return;
            input.dataset.jsPasswordInit = '1';

            const wrapper = document.createElement('span');
            wrapper.className = 'js-password-wrap';
            input.parentNode.insertBefore(wrapper, input);
            wrapper.appendChild(input);

            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'js-password-toggle';
            toggle.setAttribute('aria-label', 'Afficher le mot de passe');
            toggle.setAttribute('aria-pressed', 'false');
            toggle.innerHTML = ICON_EYE;

            toggle.addEventListener('click', () => {
                const isHidden = input.type === 'password';
                input.type = isHidden ? 'text' : 'password';
                toggle.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
                toggle.setAttribute(
                    'aria-label',
                    isHidden ? 'Masquer le mot de passe' : 'Afficher le mot de passe'
                );
                toggle.innerHTML = isHidden ? ICON_EYE_OFF : ICON_EYE;
                input.focus();
            });

            wrapper.appendChild(toggle);
        });
    }

    /**
     * 3. Validation des formulaires en temps réel (blur & input).
     */
    function initRealtimeValidation() {
        document.querySelectorAll('form input, form select, form textarea').forEach((field) => {
            if (field.type === 'hidden' || field.type === 'submit' || field.type === 'button') return;

            field.addEventListener('blur', () => {
                if (field.value !== '' || field.hasAttribute('aria-invalid')) {
                    updateFieldValidation(field);
                }
            });

            field.addEventListener('input', () => {
                if (field.hasAttribute('aria-invalid')) {
                    updateFieldValidation(field);
                }
            });
        });
    }

    /**
     * 4. Tableaux interactifs : recherche instantanée, tri des colonnes et pagination client.
     */
    function parseSortValue(text) {
        const clean = text.trim();
        if (clean === '' || clean === '—' || clean === '-') return { type: 'empty', val: '' };

        // Date dd/mm/yyyy ou dd/mm/yyyy HH:mm
        const frDate = clean.match(/^(\d{2})\/(\d{2})\/(\d{4})/);
        if (frDate) {
            return { type: 'num', val: Number(`${frDate[3]}${frDate[2]}${frDate[1]}`) };
        }
        // Date ISO yyyy-mm-dd
        const isoDate = clean.match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (isoDate) {
            return { type: 'num', val: Number(`${isoDate[1]}${isoDate[2]}${isoDate[3]}`) };
        }
        // Nombre / montant DZD / km / %
        const numCandidate = clean
            .replace(/[\s\u00A0\u202F]/g, '')
            .replace(/(DZD|DA|km|L\/100km|%|€|\$)$/i, '')
            .replace(',', '.');
        if (/^-?\d+(\.\d+)?$/.test(numCandidate)) {
            return { type: 'num', val: Number(numCandidate) };
        }
        return { type: 'str', val: clean.toLowerCase() };
    }

    function initInteractiveTables() {
        const PAGE_SIZE = 15;
        document.querySelectorAll('.ds-table-wrap > table, .table-wrap > table').forEach((table) => {
            const tbody = table.tBodies[0];
            if (!tbody) return;
            const allRows = Array.from(tbody.rows);
            if (allRows.length < 2) return;

            const wrap = table.parentElement;
            const hasServerPagination =
                wrap.nextElementSibling &&
                wrap.nextElementSibling.tagName === 'NAV' &&
                /pagination/i.test(wrap.nextElementSibling.getAttribute('aria-label') || '');

            let filteredRows = allRows.slice();
            let currentPage = 1;

            // Barre de recherche instantanée
            const toolbar = document.createElement('div');
            toolbar.className = 'js-table-toolbar';

            const search = document.createElement('input');
            search.type = 'search';
            search.className = 'js-table-search';
            search.placeholder = 'Rechercher dans ce tableau…';
            search.setAttribute('aria-label', 'Rechercher dans ce tableau');

            const countEl = document.createElement('span');
            countEl.className = 'js-table-count';
            countEl.setAttribute('aria-live', 'polite');

            toolbar.appendChild(search);
            toolbar.appendChild(countEl);
            wrap.parentNode.insertBefore(toolbar, wrap);

            // Contrôles de pagination client (uniquement si > PAGE_SIZE et pas de pagination serveur)
            let pager = null;
            let prevBtn = null;
            let nextBtn = null;
            let pageInfo = null;
            if (!hasServerPagination && allRows.length > PAGE_SIZE) {
                pager = document.createElement('nav');
                pager.className = 'js-table-pager';
                pager.setAttribute('aria-label', 'Pagination du tableau');

                prevBtn = document.createElement('button');
                prevBtn.type = 'button';
                prevBtn.className = 'ds-btn ds-btn-secondary ds-btn-sm';
                prevBtn.textContent = 'Précédent';

                pageInfo = document.createElement('span');
                pageInfo.className = 'js-table-page-info';

                nextBtn = document.createElement('button');
                nextBtn.type = 'button';
                nextBtn.className = 'ds-btn ds-btn-secondary ds-btn-sm';
                nextBtn.textContent = 'Suivant';

                prevBtn.addEventListener('click', () => {
                    if (currentPage > 1) {
                        currentPage--;
                        render();
                    }
                });
                nextBtn.addEventListener('click', () => {
                    const totalPages = Math.max(1, Math.ceil(filteredRows.length / PAGE_SIZE));
                    if (currentPage < totalPages) {
                        currentPage++;
                        render();
                    }
                });

                pager.appendChild(prevBtn);
                pager.appendChild(pageInfo);
                pager.appendChild(nextBtn);
                wrap.parentNode.insertBefore(pager, wrap.nextSibling);
            }

            function render() {
                const total = filteredRows.length;
                const usePager = pager !== null;
                const totalPages = usePager ? Math.max(1, Math.ceil(total / PAGE_SIZE)) : 1;
                if (currentPage > totalPages) currentPage = totalPages;

                const start = usePager ? (currentPage - 1) * PAGE_SIZE : 0;
                const end = usePager ? start + PAGE_SIZE : total;
                const visibleSet = new Set(filteredRows.slice(start, end));

                allRows.forEach((row) => {
                    row.hidden = !visibleSet.has(row);
                });

                countEl.textContent =
                    total === allRows.length
                        ? `${total} ligne${total > 1 ? 's' : ''}`
                        : `${total} / ${allRows.length} ligne${allRows.length > 1 ? 's' : ''}`;

                if (usePager) {
                    pager.hidden = total <= PAGE_SIZE;
                    pageInfo.textContent = `Page ${currentPage} sur ${totalPages}`;
                    prevBtn.disabled = currentPage <= 1;
                    nextBtn.disabled = currentPage >= totalPages;
                }
            }

            search.addEventListener('input', () => {
                const q = search.value.trim().toLowerCase();
                filteredRows = q === ''
                    ? allRows.slice()
                    : allRows.filter((row) => row.textContent.toLowerCase().includes(q));
                currentPage = 1;
                render();
            });

            // Tri au clic sur les en-têtes thead th
            const thead = table.tHead;
            if (thead && thead.rows[0]) {
                const headers = Array.from(thead.rows[0].cells);
                headers.forEach((th, colIdx) => {
                    const label = th.textContent.trim().toLowerCase();
                    if (label === '' || label === 'actions' || label === 'action') return;
                    th.classList.add('js-sortable');
                    th.setAttribute('aria-sort', 'none');
                    th.setAttribute('tabindex', '0');

                    const doSort = () => {
                        const asc = th.getAttribute('aria-sort') !== 'ascending';
                        headers.forEach((h) => {
                            if (h !== th && h.classList.contains('js-sortable')) {
                                h.setAttribute('aria-sort', 'none');
                            }
                        });
                        th.setAttribute('aria-sort', asc ? 'ascending' : 'descending');

                        const compare = (a, b) => {
                            const pa = parseSortValue(a.cells[colIdx]?.textContent || '');
                            const pb = parseSortValue(b.cells[colIdx]?.textContent || '');
                            if (pa.type === 'empty' && pb.type === 'empty') return 0;
                            if (pa.type === 'empty') return 1;
                            if (pb.type === 'empty') return -1;
                            let res;
                            if (pa.type === 'num' && pb.type === 'num') {
                                res = pa.val - pb.val;
                            } else {
                                res = String(pa.val).localeCompare(String(pb.val), 'fr', {
                                    sensitivity: 'base',
                                    numeric: true,
                                });
                            }
                            return asc ? res : -res;
                        };

                        allRows.sort(compare);
                        filteredRows.sort(compare);
                        allRows.forEach((row) => tbody.appendChild(row));
                        currentPage = 1;
                        render();
                    };

                    th.addEventListener('click', doSort);
                    th.addEventListener('keydown', (e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            doSort();
                        }
                    });
                });
            }

            render();
        });
    }

    /**
     * 5. Notifications Toast modernes (conversion automatique des flashs serveur).
     */
    function getToastContainer() {
        let container = document.querySelector('.js-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.className = 'js-toast-container';
            container.setAttribute('aria-live', 'polite');
            container.setAttribute('aria-relevant', 'additions');
            document.body.appendChild(container);
        }
        return container;
    }

    function showToast(message, type = 'info') {
        const container = getToastContainer();
        const toast = document.createElement('div');
        const normalized = ['success', 'error', 'warning', 'info'].includes(type) ? type : 'info';
        toast.className = `js-toast js-toast-${normalized}`;
        toast.setAttribute('role', normalized === 'error' ? 'alert' : 'status');

        const text = document.createElement('span');
        text.className = 'js-toast-message';
        text.textContent = message;

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'js-toast-close';
        close.setAttribute('aria-label', 'Fermer la notification');
        close.textContent = '×';

        let timer = null;
        const removeToast = () => {
            if (timer) clearTimeout(timer);
            toast.classList.add('js-toast-leaving');
            window.setTimeout(() => toast.remove(), 220);
        };

        close.addEventListener('click', removeToast);
        toast.addEventListener('mouseenter', () => {
            if (timer) clearTimeout(timer);
        });
        toast.addEventListener('mouseleave', () => {
            timer = window.setTimeout(removeToast, 3000);
        });

        toast.appendChild(text);
        toast.appendChild(close);
        container.appendChild(toast);
        timer = window.setTimeout(removeToast, 6000);
    }

    function initToasts() {
        window.AppToast = { show: showToast };
        document.querySelectorAll('body > p[role="status"]').forEach((flash) => {
            const msg = flash.textContent.trim();
            const type = flash.getAttribute('data-type') || 'info';
            if (msg !== '') {
                showToast(msg, type);
                flash.remove();
            }
        });
    }

    /**
     * 6. Modale de confirmation pour suppressions et actions critiques.
     */
    function openConfirmModal(message, onConfirm) {
        const overlay = document.createElement('div');
        overlay.className = 'js-modal-overlay';

        const dialog = document.createElement('div');
        dialog.className = 'js-modal';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('aria-labelledby', 'js-modal-title');

        const title = document.createElement('h3');
        title.id = 'js-modal-title';
        title.className = 'js-modal-title';
        title.textContent = 'Confirmation requise';

        const body = document.createElement('p');
        body.className = 'js-modal-body';
        body.textContent = message;

        const actions = document.createElement('div');
        actions.className = 'js-modal-actions';

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'ds-btn ds-btn-secondary';
        cancelBtn.textContent = 'Annuler';

        const confirmBtn = document.createElement('button');
        confirmBtn.type = 'button';
        confirmBtn.className = 'ds-btn ds-btn-danger';
        confirmBtn.textContent = 'Confirmer';

        const close = () => {
            document.removeEventListener('keydown', onKeyDown);
            overlay.remove();
        };

        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                close();
            }
        };

        cancelBtn.addEventListener('click', close);
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) close();
        });
        confirmBtn.addEventListener('click', () => {
            close();
            onConfirm();
        });

        actions.appendChild(cancelBtn);
        actions.appendChild(confirmBtn);
        dialog.appendChild(title);
        dialog.appendChild(body);
        dialog.appendChild(actions);
        overlay.appendChild(dialog);
        document.body.appendChild(overlay);
        document.addEventListener('keydown', onKeyDown);
        cancelBtn.focus();
    }

    function initConfirmModals() {
        document.querySelectorAll('form').forEach((form) => {
            const action = (form.getAttribute('action') || '').toLowerCase();
            if (action.includes('/logout')) return;

            const isDelete = !!form.querySelector('input[name="_method"][value="DELETE"]');
            const customMsg = form.getAttribute('data-confirm');
            if (!isDelete && !customMsg) return;

            form.addEventListener('submit', (event) => {
                if (form.dataset.jsConfirmed === '1') return;
                event.preventDefault();
                event.stopImmediatePropagation();

                const msg = customMsg || 'Êtes-vous sûr de vouloir supprimer cet élément ? Cette action est irréversible.';
                openConfirmModal(msg, () => {
                    form.dataset.jsConfirmed = '1';
                    form.submit();
                });
            }, true);
        });
    }

    /**
     * 7. Menus / panneaux repliables (<details>) : fermeture au clic extérieur et avec Échap.
     */
    function initDropdowns() {
        document.addEventListener('click', (event) => {
            document.querySelectorAll('details[open]').forEach((details) => {
                if (!details.contains(event.target)) {
                    details.removeAttribute('open');
                }
            });
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                document.querySelectorAll('details[open]').forEach((details) => {
                    details.removeAttribute('open');
                });
            }
        });

        document.querySelectorAll('details').forEach((details) => {
            details.addEventListener('toggle', () => {
                if (!details.open) return;
                const scope = details.closest('table, section, main') || document;
                scope.querySelectorAll('details[open]').forEach((other) => {
                    if (other !== details) other.removeAttribute('open');
                });
            });
        });
    }

    /**
     * Initialisation principale une fois le DOM prêt.
     */
    function init() {
        initPasswordToggles();
        initRealtimeValidation();
        initConfirmModals();
        initFormSubmissionGuard();
        initInteractiveTables();
        initToasts();
        initDropdowns();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
