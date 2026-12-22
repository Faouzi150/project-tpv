# 02 — Tokens CSS (Design System)

Tous les tokens sont définis dans `:root` du fichier `public/assets/css/design-system.css`. Ils doivent être utilisés exclusivement via des variables CSS (`var(--ds-*)`).

---

## 1. Fond & surfaces (Glassmorphism)

```css
--ds-bg-gradient: linear-gradient(135deg, #0f172a 0%, #1e3a8a 35%, #312e81 100%);
--ds-bg: #0f172a;                       /* Fallback si le dégradé ne charge pas */
--ds-glass: rgba(255, 255, 255, 0.52);  /* Surface verre principale */
--ds-glass-soft: rgba(255, 255, 255, 0.35); /* Surface verre plus transparente */
--ds-glass-border: rgba(255, 255, 255, 0.40); /* Bordure des surfaces verre */
--ds-glass-border-soft: rgba(255, 255, 255, 0.25);
--ds-glass-blur: blur(16px) saturate(180%);
--ds-glass-blur-soft: blur(8px) saturate(150%);
--ds-shadow: 0 10px 30px rgba(0, 0, 0, 0.25);
--ds-shadow-sm: 0 4px 12px rgba(0, 0, 0, 0.15);
--ds-shadow-lg: 0 20px 40px rgba(0, 0, 0, 0.30);
```

---

## 2. Couleurs de texte

```css
--ds-text-inverse: #f8fafc;            /* Texte sur fond dégradé sombre */
--ds-text-muted: #94a3b8;              /* Texte secondaire sur fond sombre */
--ds-text-glass: #0f172a;              /* Texte sur surface verre claire */
--ds-text-glass-muted: #334155;        /* Texte secondaire sur verre */
```

---

## 3. Accent principal (action)

```css
--ds-accent: #2563eb;                  /* Bleu électrique — actions primaires */
--ds-accent-hover: #1d4ed8;
--ds-accent-pressed: #1e40af;
--ds-accent-glass: rgba(37, 99, 235, 0.15); /* Fond teinté léger pour badge accent */
```

---

## 4. États sémantiques (texte + fond teinté sur verre)

```css
--ds-success-text: #15803d;
--ds-success-bg: rgba(34, 197, 94, 0.12);
--ds-success-border: rgba(34, 197, 94, 0.35);

--ds-warning-text: #b45309;
--ds-warning-bg: rgba(251, 191, 36, 0.12);
--ds-warning-border: rgba(251, 191, 36, 0.35);

--ds-danger-text: #dc2626;
--ds-danger-bg: rgba(239, 68, 68, 0.12);
--ds-danger-border: rgba(239, 68, 68, 0.35);

--ds-info-text: #2563eb;
--ds-info-bg: rgba(37, 99, 235, 0.12);
--ds-info-border: rgba(37, 99, 235, 0.35);

--ds-neutral-text: #64748b;
--ds-neutral-bg: rgba(148, 163, 184, 0.10);
--ds-neutral-border: rgba(148, 163, 184, 0.25);
```

---

## 5. Formes & rythme

```css
--ds-radius: 16px;                     /* Coins principaux (cartes, modaux) */
--ds-radius-sm: 10px;                  /* Petits éléments (badges, inputs) */
--ds-radius-lg: 24px;                  /* Grands conteneurs */

--ds-space-1: 0.5rem;                  /* 8px */
--ds-space-2: 1rem;                    /* 16px */
--ds-space-3: 1.5rem;                  /* 24px */
--ds-space-4: 2rem;                    /* 32px */
--ds-space-6: 3rem;                    /* 48px */
```

---

## 6. Typographie

```css
--ds-font: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
--ds-font-size-sm: 0.875rem;           /* 14px — texte secondaire */
--ds-font-size-base: 1rem;             /* 16px — texte courant */
--ds-font-size-lg: 1.125rem;           /* 18px — texte important */
--ds-font-size-xl: 1.25rem;            /* 20px — sous-titres */
--ds-font-size-2xl: 1.5rem;            /* 24px — titres de section */
--ds-font-size-3xl: 2rem;              /* 32px — titres principaux */

--ds-line-height: 1.6;                 /* Interligne aérée pour la lisibilité */
--ds-font-weight-regular: 400;
--ds-font-weight-medium: 500;
--ds-font-weight-semibold: 600;
--ds-font-weight-bold: 700;
```

---

## 7. Transitions & animations

```css
--ds-transition-fast: 150ms ease;
--ds-transition: 220ms ease;
--ds-transition-slow: 350ms ease;
```

---

## 8. Cibles tactiles

```css
--ds-touch-target: 44px;               /* Minimum pour tout élément interactif */
```

---

## 💡 Exemple d'utilisation dans une vue PHP

```html
<div class="ds-card">
  <h2 class="ds-title">Mes bus</h2>
  <button class="ds-btn ds-btn-primary">+ Ajouter un bus 🚌</button>
</div>
```

---

## 📄 Fichiers associés

- `01-directions-artistique.md` — charte graphique
- `04-composants.md` — composants utilisant ces tokens
- `public/assets/css/design-system.css` — implémentation concrète