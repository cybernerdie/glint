---
version: alpha
name: Glint
description: A compact observability console with an ember accent and quiet data surfaces.
colors:
  dark-background: "#0A0A0C"
  dark-surface: "#111114"
  dark-text: "#F4F4F5"
  light-background: "#F5F6F8"
  light-surface: "#FFFFFF"
  light-text: "#1A2029"
  dark-accent: "#ED5E2B"
  light-accent: "#B6401B"
typography:
  sans:
    fontFamily: "Figtree, system-ui, sans-serif"
  mono:
    fontFamily: "JetBrains Mono, monospace"
rounded:
  DEFAULT: "8px"
  sm: "6px"
  md: "8px"
  lg: "12px"
spacing:
  sidebar-width: "220px"
  content-width: "1200px"
  page-gutter: "32px"
components:
  button: {}
  panel: {}
  table: {}
  input: {}
  badge: {}
  chart: {}
---

# Glint design system

## Overview

Glint is an operator's console for inspecting AI requests, traces, costs, and alerts. The visual reference is a compact instrument panel: clear hierarchy, dense but legible data, and one ember accent for action and cost. The interface is English. Its audience and usage are defined by the package's observability routes; no market or locale beyond that is assumed.

The canonical tokens and component rules live in `resources/views/layout.blade.php`. This file documents those rules; it does not generate CSS. New dashboard views should reuse that layout and its CSS variables. The Pulse card follows its host dashboard theme separately.

## Colors

Dark mode uses near black layers and pale text. Light mode uses cool paper gray around white panels. Both palettes use semantic success, warning, error, and info colors. Orange marks primary actions, active navigation, and cost or volume charts. Borders and text hierarchy carry the rest of the structure. The theme initializes before paint from `glint:theme` in local storage, then falls back to the system preference. The topbar control switches palettes. Chart colors come from the same CSS tokens and update when the theme changes. Focus and selection colors also have theme tokens.

## Typography and layout

Figtree is the UI face. JetBrains Mono identifies timestamps, identifiers, prices, and other technical values. The left sidebar is 220px on desktop; content is centered with a 1200px maximum and 32px gutters. At narrow widths, the sidebar becomes a collapsible top navigation and the content gutter contracts to 16px. Tables can scroll horizontally on phones while keeping columns legible.

## Elevation and shapes

Surfaces differ through tone and hairline borders. Sticky navigation uses a translucent canvas and a subtle blur. Shadows are reserved for overlays and the brand mark. Panels use the shared 12px radius, controls use 8px, and small elements use 6px.

## Components and states

Buttons, inputs, panels, tables, badges, charts, and navigation use layout tokens for default, hover, active, focus, and semantic states. Disabled controls keep their geometry and lower their emphasis. Loading feedback should preserve page structure; the existing soft navigation indicator and panel empty states are the defaults. Error and success messages use their semantic surface, text, and border tokens. Icons are small outline SVGs paired with labels for actions. Motion is brief and functional, and the layout honors reduced motion.

Keep all new chart fills, grid lines, and tooltips tied to CSS tokens. Preserve numeric alignment and provide the table or metric values alongside visual charts. Use concise labels and explicit units.

## Do's and don'ts

- Do use the shared palette and component classes in `layout.blade.php` for dashboard routes.
- Do review both themes at desktop and mobile widths after changing a shared view.
- Don't add hardcoded dark backgrounds or light only text to a page view.
- Don't use the ember accent as general decoration; it carries navigation, action, and chart meaning.
