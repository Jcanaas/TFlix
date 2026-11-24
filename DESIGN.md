---
name: "TFlix"
source: "design/tokens.css"
colors:
  bg: "#141514"
  surface-1: "#1B1D1C"
  surface-2: "#282A29"
  surface-3: "#343736"
  line: "#3B3F3D"
  text: "#EDEDED"
  text-2: "#B8B8B8"
  text-3: "#A1A1A1"
  accent: "#20DF80"
  on-accent: "#0B0B0F"
  ok: "#52E08D"
  warn: "#E0B152"
  danger: "#E15662"
  info: "#52B1E0"
typography:
  font-ui: "system-ui, -apple-system, \"Segoe UI\", sans-serif"
  font-mono: "ui-monospace, \"Cascadia Mono\", monospace"
  fs-xs: "12px"
  fs-sm: "14px"
  fs-md: "16px"
  fs-lg: "20px"
  fs-xl: "28px"
spacing:
  sp-1: "4px"
  sp-2: "8px"
  sp-3: "12px"
  sp-4: "16px"
  sp-6: "24px"
  sp-8: "32px"
rounded:
  r-sm: "4px"
  r: "8px"
  r-lg: "16px"
  r-full: "999px"
---

# Sistema de diseño · TFlix

> Generado a partir de `design/tokens.css` y `ui_inventory.json`. No lo edites fuera de la sección manual: se regenera con `python -m actions.ide_design`.
<!-- design:source tokens=design/tokens.css inventory=ui_inventory.json -->

<!-- design:manual -->
## Composición y criterio

Estilo pedido: **Netflix clone negro verde**. Tema: ambos. Accesibilidad: contraste AA (≥ 4,5:1) comprobado al generar los tokens.

- Jerarquía por superficies (`--surface-1` < `--surface-2` < `--surface-3`) y un solo acento (`--accent`) para lo interactivo.
- Estados (`--ok`, `--warn`, `--danger`, `--info`) siempre con icono o texto, nunca solo color.
- Antes de crear un componente nuevo, mira `ui_inventory.json`; al crear uno, añádelo ahí.
<!-- /design:manual -->

## colors

| Token | Valor |
|---|---|
| `--bg` | `#141514` |
| `--surface-1` | `#1B1D1C` |
| `--surface-2` | `#282A29` |
| `--surface-3` | `#343736` |
| `--line` | `#3B3F3D` |
| `--text` | `#EDEDED` |
| `--text-2` | `#B8B8B8` |
| `--text-3` | `#A1A1A1` |
| `--accent` | `#20DF80` |
| `--on-accent` | `#0B0B0F` |
| `--ok` | `#52E08D` |
| `--warn` | `#E0B152` |
| `--danger` | `#E15662` |
| `--info` | `#52B1E0` |

## typography

| Token | Valor |
|---|---|
| `--font-ui` | `system-ui, -apple-system, "Segoe UI", sans-serif` |
| `--font-mono` | `ui-monospace, "Cascadia Mono", monospace` |
| `--fs-xs` | `12px` |
| `--fs-sm` | `14px` |
| `--fs-md` | `16px` |
| `--fs-lg` | `20px` |
| `--fs-xl` | `28px` |

## spacing

| Token | Valor |
|---|---|
| `--sp-1` | `4px` |
| `--sp-2` | `8px` |
| `--sp-3` | `12px` |
| `--sp-4` | `16px` |
| `--sp-6` | `24px` |
| `--sp-8` | `32px` |

## rounded

| Token | Valor |
|---|---|
| `--r-sm` | `4px` |
| `--r` | `8px` |
| `--r-lg` | `16px` |
| `--r-full` | `999px` |

## Reglas

- Usa SIEMPRE los tokens (`var(--…)`): ningún color, radio ni espaciado literal fuera del archivo de tokens.
- Si falta un componente o un token, propónlo y añádelo al sistema antes de inventar uno local.
