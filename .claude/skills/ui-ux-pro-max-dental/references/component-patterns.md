# Component Patterns — Dental Quiz Design System

Padrões prontos para copiar e colar em componentes React.

## Option Grid (Most Common)

```jsx
import styles from './OptionGrid.module.css';

export function OptionGrid({ options, onSelect, columns = 2 }) {
  return (
    <div className={`${styles.grid} grid gap-3 max-w-2xl mx-auto`}
         style={{ gridTemplateColumns: `repeat(${columns}, 1fr)` }}>
      {options.map((opt) => (
        <button
          key={opt.id}
          onClick={() => onSelect(opt.id)}
          className={styles.option}
          aria-label={`${opt.title}: ${opt.description}`}
        >
          <span className={styles.optionTitle}>{opt.title}</span>
          <span className={styles.optionDesc}>{opt.description}</span>
        </button>
      ))}
    </div>
  );
}
```

CSS Module (`OptionGrid.module.css`):
```css
.grid {
  display: grid;
  gap: 12px;
}

.option {
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.06);
  padding: 24px 20px;
  text-align: center;
  cursor: pointer;
  transition: all 0.35s cubic-bezier(0.16, 1, 0.3, 1);
  border-radius: 4px;
  position: relative;
  overflow: hidden;
}

.option::after {
  content: '';
  position: absolute;
  inset: 0;
  background: linear-gradient(135deg, rgba(196, 168, 122, 0.02), transparent);
  opacity: 0;
  transition: opacity 0.3s;
}

.option:hover {
  background: rgba(255, 255, 255, 0.06);
  border-color: rgba(196, 168, 122, 0.15);
  transform: translateY(-3px);
}

.option:hover::after {
  opacity: 1;
}

.optionTitle {
  display: block;
  font-family: 'DM Sans', sans-serif;
  font-size: 1.05rem;
  font-weight: 600;
  color: #F0F0F0;
  margin-bottom: 3px;
  line-height: 1.3;
  position: relative;
  z-index: 1;
}

.optionDesc {
  display: block;
  font-size: 0.7rem;
  color: #5A5A5A;
  line-height: 1.5;
  position: relative;
  z-index: 1;
}

@media (max-width: 640px) {
  .option {
    padding: 18px 16px;
  }

  .optionTitle {
    font-size: 0.95rem;
  }
}
```

## Empathy Box

```jsx
import styles from './EmpathyBox.module.css';

export function EmpathyBox({ children }) {
  return (
    <div className={styles.container}>
      <span className={styles.label}>Dr. Alvernaz</span>
      <p className={styles.content}>{children}</p>
    </div>
  );
}
```

CSS Module:
```css
.container {
  position: relative;
  max-width: 540px;
  margin: 0 auto 32px;
  padding: 24px 28px;
  background: rgba(184, 160, 128, 0.04);
  border: 1px solid rgba(196, 168, 122, 0.15);
  border-left: 3px solid #8A7560;
  text-align: left;
}

.label {
  position: absolute;
  top: -10px;
  left: 20px;
  background: #060606;
  padding: 0 10px;
  font-size: 0.55rem;
  letter-spacing: 3px;
  text-transform: uppercase;
  color: #8A7560;
  font-weight: 500;
}

.content {
  font-family: 'Cormorant', Georgia, serif;
  font-size: 1.05rem;
  font-style: italic;
  color: #999;
  line-height: 1.65;
  margin: 0;
}
```

## CTA Button (WhatsApp)

```jsx
export function CtaButton({ whatsappNumber, message, children }) {
  const encodedMsg = encodeURIComponent(message);
  const href = `https://wa.me/${whatsappNumber}?text=${encodedMsg}`;

  return (
    <a
      href={href}
      target="_blank"
      rel="noopener noreferrer"
      className="inline-flex items-center gap-3 bg-cta hover:bg-cta-h text-white px-11 py-5 font-semibold uppercase text-sm letter-spacing-wide transition-all duration-300 hover:shadow-lg hover:-translate-y-0.5"
    >
      <WhatsAppIcon />
      {children}
    </a>
  );
}

function WhatsAppIcon() {
  return (
    <svg viewBox="0 0 24 24" width="20" height="20" fill="white">
      <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/>
      <path d="M12 0C5.373 0 0 5.373 0 12c0 2.625.846 5.059 2.284 7.034L.789 23.492l4.637-1.467A11.932 11.932 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 21.818c-2.168 0-4.18-.587-5.916-1.613l-.424-.253-2.752.871.885-2.685-.278-.442A9.776 9.776 0 012.182 12 9.818 9.818 0 0112 2.182 9.818 9.818 0 0121.818 12 9.818 9.818 0 0112 21.818z"/>
    </svg>
  );
}
```

## Back Button

```jsx
export function BackButton({ onClick }) {
  return (
    <button
      onClick={onClick}
      className="inline-flex items-center gap-1.5 text-sm uppercase letter-spacing-wide text-gray-600 hover:text-gray-300 transition-colors mt-6"
      aria-label="Voltar para o passo anterior"
    >
      <svg viewBox="0 0 24 24" width="14" height="14" stroke="currentColor" fill="none" strokeWidth="2">
        <polyline points="15 18 9 12 15 6"/>
      </svg>
      Voltar
    </button>
  );
}
```

## Progress Bar

```jsx
export function ProgressBar({ percentage }) {
  return (
    <div className="fixed top-16 left-0 right-0 h-0.5 bg-black/5 z-50">
      <div
        className="h-full bg-gradient-to-r from-gold-dark to-gold transition-all duration-700 cubic-bezier-custom"
        style={{ width: `${percentage}%` }}
        role="progressbar"
        aria-valuenow={percentage}
        aria-valuemin={0}
        aria-valuemax={100}
      />
    </div>
  );
}
```

## Accessibility Checklist Template

Before pushing any component:

```jsx
// ✅ Semantic HTML
<section aria-labelledby="step-title">
  <h2 id="step-title">Passo 1 de 6</h2>
  {/* Content */}
</section>

// ✅ Form with accessible labels
<label htmlFor="email">Email</label>
<input id="email" type="email" aria-required="true" />

// ✅ Icon buttons need aria-label
<button aria-label="Próximo passo">→</button>

// ✅ Color not only cue
<div style={{ color: 'red', fontWeight: 'bold' }}>Error message</div>

// ✅ Touch targets 44x44px minimum
<button className="px-6 py-3"> {/* ~48x48px */}

// ✅ Focus states visible
.button:focus {
  outline: 2px solid #C4A87A;
  outline-offset: 2px;
}
```
