# Widget Overflow Contract (v1)

> **Status:** Stable (plugins depend on this contract)
> **Depends on:** None
> **Depended on by:** All inline_widget plugins

---

## The Contract

On the dashboard, `.dash-widget-body` uses `overflow: clip`, NOT `hidden`, NOT `auto`, NOT `scroll`.

```css
.dash-widget-body {
  overflow: clip;
}
```

This is a **hard contract**. Changing this property breaks plugin sticky positioning.

---

## Why This Matters

`overflow: clip` and `overflow: hidden` look identical visually: both clip content that exceeds the container. But they behave differently for layout:

| Property         | Creates scroll container? | `position: sticky` works inside? |
|------------------|--------------------------|----------------------------------|
| `overflow: clip`   | NO                       | YES: sticky binds to page scroll |
| `overflow: hidden` | YES                      | NO: sticky binds to the hidden scroll container |
| `overflow: auto`   | YES                      | NO: same problem as hidden |
| `overflow: scroll`  | YES                      | NO: same problem |

When a plugin places `position: sticky` on an element inside `.dash-widget-body` (like a save button at the bottom or a section header), it needs to stick relative to the **page-level scroll**, not a nested scroll container. `overflow: clip` is the only overflow value that clips visual overflow without creating a scrolling context.

---

(While an app is open as its own page, its `.dash-widget-body` is that page's one scroll: see KIT-OF-PARTS-v1.md, "Focus view". A sticky element then sticks to the page.)

---

## Who Depends on This

Any app registered with `bridge_type: 'inline_widget'` that uses `position: sticky`.

A section header that sticks below the dashboard's top bars:
```css
.my-app .my-section-header {
  position: sticky;
  top: calc(var(--dash-top-h) + var(--dash-sticky-h));
}
```
With `overflow: hidden` on `.dash-widget-body`, this header would stick at the top of an invisible scroll container and never appear sticky to the person.

An action bar that sticks to the bottom of the screen:
```css
.my-app .my-actions {
  position: sticky;
  bottom: 0;
}
```

---

## What You Must NOT Do

1. **Do NOT change `overflow: clip` to `overflow: hidden`** on `.dash-widget-body`. It looks the same but breaks sticky positioning in all plugins.

2. **Do NOT add `overflow-y: auto` or `max-height`** to `.dash-widget-body`. A scroll inside the scrolling dashboard traps the finger and breaks sticky elements.

3. **Do NOT add `contain: layout`** to `.dash-widget-body` or its parent. CSS containment creates a new formatting context that traps sticky positioning.

---

## What You CAN Do

- Add `overflow: clip` to **child** containers within `.dash-widget-body` if a specific widget needs visual clipping. The contract only applies to `.dash-widget-body` itself.
- Use `overflow-clip-margin` to adjust how far clipping extends beyond the border box.
- Add `isolation: isolate` to widget containers (this creates a stacking context for z-index but does NOT affect scroll containers).

---

## Testing Checklist

After any CSS change to `.dash-widget-body` or its ancestors:

1. A widget with a sticky section header → scroll the page → the header sticks below the top bars
2. A widget with a sticky action bar → its buttons are visible without scrolling inside the widget
3. On mobile (<820px) → verify no double-scroll (page scrolls as one document, no nested scrollbars inside widgets)

---

*End of Widget Overflow Contract v1*
