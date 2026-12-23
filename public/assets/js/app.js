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
     * 2. Bouton afficher / masquer pour tous les champs mot de passe.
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
            toggle.textContent = 'Afficher';

            toggle.addEventListener('click', () => {
                const isHidden = input.type === 'password';
                input.type = isHidden ? 'text' : 'password';
                toggle.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
                toggle.setAttribute(
                    'aria-label',
                    isHidden ? 'Masquer le mot de passe' : 'Afficher le mot de passe'
                );
                toggle.textContent = isHidden ? 'Masquer' : 'Afficher';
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
     * Initialisation principale une fois le DOM prêt.
     */
    function init() {
        initPasswordToggles();
        initRealtimeValidation();
        initFormSubmissionGuard();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
