# EzBizi brand kit

Built 2026-12-02 from Jose's vector master `source/ezbizi-apple.svg`. Every EzBizi letter, the i-dots and the arrow are the master's own paths, never redrawn. PNGs are rendered from SVG by headless Chromium at exact pixel size; every size below was read back from the file.

![overview](overview.png)

## Colours

| Role | Value |
|---|---|
| EzBizi accent ("Ez", i-dots) | `#00AEEF` |
| EzChat background gradient | `#008A51` -> `#00A862` -> `#0DBB76`; "Ez" `#00B368` |
| EzTech background gradient | `#9E0713` -> `#C90D1D` -> `#DA2F3C`; "Ez" `#E3101F` |
| "Chat" / "Tech" | ink `#0D151D` |
| Dark background gradient (bottom-left to top-right) | `#0D151D` -> `#0C1721` (8%) -> `#07344A` |
| Word + arrow on dark | `#FFFFFF` |
| Word + arrow on light | `#000000` |
| iOS 18 tinted | accent `#A6A6A6`, word `#FFFFFF` (grayscale) |

## Rules used

- **Wordmark** at 65 px and up; **monogram** ("Ez" + the arrow, cut from the wordmark's paths) at 64 px and below.
- **iOS**: full-bleed gradient, no alpha in any AppIcon PNG, mark 72% wide and centred (Jose's master sits 65 units above centre at 2001; the kit centres it). iOS 18 dark/tinted are transparent with a light glyph, in `AppIcon-ios18.appiconset` (Xcode 16 single-size set with appearances).
- **Android**: adaptive foreground/background/monochrome at 108dp (108-432 px), mark inside the 66% safe circle; legacy `ic_launcher` is an opaque square like today's files. `mipmap-anydpi-v26/ic_launcher.xml` now points the background at `@mipmap/ic_launcher_background` (a gradient PNG) instead of a flat colour; `values/ic_launcher_background.xml` keeps a flat fallback.
- **macOS**: Apple template (824 px body in a 1024 canvas, 185.4 px corner, soft shadow).
- **Light mode** sets (`apps/<app>/light/`): white background, black word + arrow, accent "Ez".
- Every file that replaces an existing repo file has the same name and pixel size as that file (checked before writing).

## EzChat and EzTech (approved by Jose 12-02, "U1")

- **Icon:** darker app-colour gradient (green, red); a large near-white glyph in the middle (EzChat: chat bubble; EzTech: an upright, geometric 8-tooth gear); the name across it with "Ez" in the app colour, like EzBizi's cyan "Ez", and "Chat"/"Tech" in ink; the real coloured "By EzBizi" wordmark under it; soft drop shadows, no outlines.
- **Small sizes:** 180 px and up shows everything; under 180 px it is the white glyph plus the name (white "Ez" there, because it sits on the colour); 64 px and below is the white glyph only.
- **Letters:** "Chat"/"Tech" are built on the EzBizi letter system (same 20.9 degree slant, cap and x-height, stroke weights, corner rounding, spacing); the C is the master's E without its middle bar.
- **Logo files** (`wordmark/ezchat-*`, `wordmark/eztech-*`) are the same lockup without the icon square; **monogram files** are the glyph alone.
- **Generator:** `node _build/fullset.js ezchat:A eztech:A` rebuilds every EzChat/EzTech file in this kit.

## Drop-in map (the desk does the copying; nothing outside assets/brand was changed)

| Kit file | Replaces |
|---|---|
| apps/ezbizi/ios/AppIcon.appiconset/* | client/ios/Runner/Assets.xcassets/AppIcon.appiconset/* |
| apps/ezbizi/macos/AppIcon.appiconset/* | client/macos/Runner/Assets.xcassets/AppIcon.appiconset/* |
| apps/ezbizi/windows/app_icon.ico | client/windows/runner/resources/app_icon.ico |
| client-dropin/android/mipmap-*/ic_launcher{,_ezchat,_eztech}.png | client/android/app/src/main/res/mipmap-*/ (same names) |
| apps/ezchat/{ios,macos,android}/..., apps/eztech/... | assets/logo/ezchat/..., assets/logo/eztech/... (same names, plus new background/monochrome layers) |
| web/favicon.png, web/icons/* | client/web/favicon.png, client/web/icons/* |
| web/public/favicon.ico | public/favicon.ico (today a 0-byte file) |
| integrations/logo-oauth-120.png | assets/logo/logo-oauth-120.png |
| integrations/marketplace/* | assets/marketplace/* |
| integrations/play-feature-graphic/ezbizi-feature-1024x500-dark.png | assets/logo/feature-graphic-1024x500.png |
| apps/<app>/ios/LaunchImage.imageset/* | assets/logo/<app>/ios/LaunchImage.imageset/* (client/ios LaunchImage is a 1x1 placeholder today) |
| apps/<app>/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | assets/logo/<app>/<app>-1024.png, assets/logo/app-icon-1024.png |
| apps/<app>/android/play-icon-512.png | assets/logo/<app>/<app>-512.png, assets/logo/app-icon-512.png |

client/web/index.html uses Icon-192 as the apple-touch-icon; `web/apple-touch-icon.png` (180) is the correct size if the desk wants to point it there.

## Files (522)

### Wordmarks

| File | Pixels | Bytes | Use |
|---|---|---|---|
| wordmark/ezbizi-wordmark-black-1024.png | 1024x362 | 16.7 KB | One-colour black (print, fax, stamps, embossing), transparent |
| wordmark/ezbizi-wordmark-black-2048.png | 2048x724 | 39.5 KB | One-colour black (print, fax, stamps, embossing), transparent |
| wordmark/ezbizi-wordmark-black-512.png | 512x181 | 7.6 KB | One-colour black (print, fax, stamps, embossing), transparent |
| wordmark/ezbizi-wordmark-black.svg | vector (1525x539 units) | 4.0 KB | One-colour black (print, fax, stamps, embossing) |
| wordmark/ezbizi-wordmark-dark-1024.png | 1024x362 | 19.8 KB | Wordmark for dark backgrounds (Bizi + arrow white), transparent |
| wordmark/ezbizi-wordmark-dark-2048.png | 2048x724 | 46.8 KB | Wordmark for dark backgrounds (Bizi + arrow white), transparent |
| wordmark/ezbizi-wordmark-dark-512.png | 512x181 | 8.8 KB | Wordmark for dark backgrounds (Bizi + arrow white), transparent |
| wordmark/ezbizi-wordmark-dark.svg | vector (1525x539 units) | 4.0 KB | Wordmark for dark backgrounds (Bizi + arrow white) |
| wordmark/ezbizi-wordmark-light-1024.png | 1024x362 | 19.2 KB | Wordmark for light backgrounds (Bizi + arrow black), transparent |
| wordmark/ezbizi-wordmark-light-2048.png | 2048x724 | 45.1 KB | Wordmark for light backgrounds (Bizi + arrow black), transparent |
| wordmark/ezbizi-wordmark-light-512.png | 512x181 | 8.6 KB | Wordmark for light backgrounds (Bizi + arrow black), transparent |
| wordmark/ezbizi-wordmark-light.svg | vector (1525x539 units) | 4.0 KB | Wordmark for light backgrounds (Bizi + arrow black) |
| wordmark/ezbizi-wordmark-white-1024.png | 1024x362 | 17.7 KB | One-colour white (photos, coloured backgrounds), transparent |
| wordmark/ezbizi-wordmark-white-2048.png | 2048x724 | 41.5 KB | One-colour white (photos, coloured backgrounds), transparent |
| wordmark/ezbizi-wordmark-white-512.png | 512x181 | 7.9 KB | One-colour white (photos, coloured backgrounds), transparent |
| wordmark/ezbizi-wordmark-white.svg | vector (1525x539 units) | 4.0 KB | One-colour white (photos, coloured backgrounds) |
| wordmark/ezchat-wordmark-black-1024.png | 1024x769 | 25.9 KB | EzChat logo (U1 lockup) one colour black, transparent |
| wordmark/ezchat-wordmark-black-2048.png | 2048x1539 | 60.2 KB | EzChat logo (U1 lockup) one colour black, transparent |
| wordmark/ezchat-wordmark-black-512.png | 512x385 | 11.2 KB | EzChat logo (U1 lockup) one colour black, transparent |
| wordmark/ezchat-wordmark-black.svg | vector (724x544 units) | 12.6 KB | EzChat logo (U1 lockup) one colour black |
| wordmark/ezchat-wordmark-dark-1024.png | 1024x778 | 190.4 KB | EzChat logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezchat-wordmark-dark-2048.png | 2048x1557 | 629.9 KB | EzChat logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezchat-wordmark-dark-512.png | 512x389 | 69.6 KB | EzChat logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezchat-wordmark-dark.svg | vector (759x577 units) | 13.2 KB | EzChat logo (U1 lockup) for dark backgrounds |
| wordmark/ezchat-wordmark-light-1024.png | 1024x769 | 159.6 KB | EzChat logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezchat-wordmark-light-2048.png | 2048x1539 | 532.2 KB | EzChat logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezchat-wordmark-light-512.png | 512x385 | 57.5 KB | EzChat logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezchat-wordmark-light.svg | vector (724x544 units) | 13.0 KB | EzChat logo (U1 lockup) for light backgrounds |
| wordmark/ezchat-wordmark-white-1024.png | 1024x769 | 28.1 KB | EzChat logo (U1 lockup) one colour white, transparent |
| wordmark/ezchat-wordmark-white-2048.png | 2048x1539 | 64.7 KB | EzChat logo (U1 lockup) one colour white, transparent |
| wordmark/ezchat-wordmark-white-512.png | 512x385 | 12.3 KB | EzChat logo (U1 lockup) one colour white, transparent |
| wordmark/ezchat-wordmark-white.svg | vector (724x544 units) | 12.6 KB | EzChat logo (U1 lockup) one colour white |
| wordmark/eztech-wordmark-black-1024.png | 1024x1024 | 29.8 KB | EzTech logo (U1 lockup) one colour black, transparent |
| wordmark/eztech-wordmark-black-2048.png | 2048x2048 | 70.5 KB | EzTech logo (U1 lockup) one colour black, transparent |
| wordmark/eztech-wordmark-black-512.png | 512x512 | 13.2 KB | EzTech logo (U1 lockup) one colour black, transparent |
| wordmark/eztech-wordmark-black.svg | vector (644x644 units) | 13.6 KB | EzTech logo (U1 lockup) one colour black |
| wordmark/eztech-wordmark-dark-1024.png | 1024x1025 | 234.0 KB | EzTech logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/eztech-wordmark-dark-2048.png | 2048x2051 | 747.5 KB | EzTech logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/eztech-wordmark-dark-512.png | 512x513 | 76.5 KB | EzTech logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/eztech-wordmark-dark.svg | vector (694x695 units) | 14.2 KB | EzTech logo (U1 lockup) for dark backgrounds |
| wordmark/eztech-wordmark-light-1024.png | 1024x1024 | 192.6 KB | EzTech logo (U1 lockup) for light backgrounds, transparent |
| wordmark/eztech-wordmark-light-2048.png | 2048x2048 | 659.6 KB | EzTech logo (U1 lockup) for light backgrounds, transparent |
| wordmark/eztech-wordmark-light-512.png | 512x512 | 62.1 KB | EzTech logo (U1 lockup) for light backgrounds, transparent |
| wordmark/eztech-wordmark-light.svg | vector (644x644 units) | 13.9 KB | EzTech logo (U1 lockup) for light backgrounds |
| wordmark/eztech-wordmark-white-1024.png | 1024x1024 | 32.4 KB | EzTech logo (U1 lockup) one colour white, transparent |
| wordmark/eztech-wordmark-white-2048.png | 2048x2048 | 76.4 KB | EzTech logo (U1 lockup) one colour white, transparent |
| wordmark/eztech-wordmark-white-512.png | 512x512 | 14.3 KB | EzTech logo (U1 lockup) one colour white, transparent |
| wordmark/eztech-wordmark-white.svg | vector (644x644 units) | 13.6 KB | EzTech logo (U1 lockup) one colour white |

### Monograms (Ez + arrow, for 64 px and below)

| File | Pixels | Bytes | Use |
|---|---|---|---|
| monogram/ezbizi-monogram-black-128.png | 128x128 | 1.7 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, black scheme, square transparent |
| monogram/ezbizi-monogram-black-16.png | 16x16 | 291 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, black scheme, square transparent |
| monogram/ezbizi-monogram-black-256.png | 256x256 | 3.6 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, black scheme, square transparent |
| monogram/ezbizi-monogram-black-32.png | 32x32 | 508 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, black scheme, square transparent |
| monogram/ezbizi-monogram-black-48.png | 48x48 | 703 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, black scheme, square transparent |
| monogram/ezbizi-monogram-black-512.png | 512x512 | 8.1 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, black scheme, square transparent |
| monogram/ezbizi-monogram-black-64.png | 64x64 | 952 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, black scheme, square transparent |
| monogram/ezbizi-monogram-black.svg | vector (667x508 units) | 1.5 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, black scheme |
| monogram/ezbizi-monogram-dark-128.png | 128x128 | 2.0 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, dark scheme, square transparent |
| monogram/ezbizi-monogram-dark-16.png | 16x16 | 356 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, dark scheme, square transparent |
| monogram/ezbizi-monogram-dark-256.png | 256x256 | 4.3 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, dark scheme, square transparent |
| monogram/ezbizi-monogram-dark-32.png | 32x32 | 609 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, dark scheme, square transparent |
| monogram/ezbizi-monogram-dark-48.png | 48x48 | 831 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, dark scheme, square transparent |
| monogram/ezbizi-monogram-dark-512.png | 512x512 | 9.9 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, dark scheme, square transparent |
| monogram/ezbizi-monogram-dark-64.png | 64x64 | 1.1 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, dark scheme, square transparent |
| monogram/ezbizi-monogram-dark.svg | vector (667x508 units) | 1.5 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, dark scheme |
| monogram/ezbizi-monogram-light-128.png | 128x128 | 2.0 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, light scheme, square transparent |
| monogram/ezbizi-monogram-light-16.png | 16x16 | 350 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, light scheme, square transparent |
| monogram/ezbizi-monogram-light-256.png | 256x256 | 4.2 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, light scheme, square transparent |
| monogram/ezbizi-monogram-light-32.png | 32x32 | 605 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, light scheme, square transparent |
| monogram/ezbizi-monogram-light-48.png | 48x48 | 826 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, light scheme, square transparent |
| monogram/ezbizi-monogram-light-512.png | 512x512 | 9.7 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, light scheme, square transparent |
| monogram/ezbizi-monogram-light-64.png | 64x64 | 1.1 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, light scheme, square transparent |
| monogram/ezbizi-monogram-light.svg | vector (667x508 units) | 1.5 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, light scheme |
| monogram/ezbizi-monogram-white-128.png | 128x128 | 1.7 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, white scheme, square transparent |
| monogram/ezbizi-monogram-white-16.png | 16x16 | 292 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, white scheme, square transparent |
| monogram/ezbizi-monogram-white-256.png | 256x256 | 3.9 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, white scheme, square transparent |
| monogram/ezbizi-monogram-white-32.png | 32x32 | 509 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, white scheme, square transparent |
| monogram/ezbizi-monogram-white-48.png | 48x48 | 705 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, white scheme, square transparent |
| monogram/ezbizi-monogram-white-512.png | 512x512 | 8.6 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, white scheme, square transparent |
| monogram/ezbizi-monogram-white-64.png | 64x64 | 953 B | EzBizi monogram "Ez" + arrow for sizes <= 64 px, white scheme, square transparent |
| monogram/ezbizi-monogram-white.svg | vector (667x508 units) | 1.5 KB | EzBizi monogram "Ez" + arrow for sizes <= 64 px, white scheme |
| monogram/ezchat-monogram-black-128.png | 128x128 | 1.4 KB | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-16.png | 16x16 | 250 B | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-256.png | 256x256 | 2.9 KB | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-32.png | 32x32 | 421 B | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-48.png | 48x48 | 600 B | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-512.png | 512x512 | 6.4 KB | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-64.png | 64x64 | 748 B | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black.svg | vector (524x397 units) | 1.6 KB | EzChat glyph (monogram), black scheme |
| monogram/ezchat-monogram-dark-128.png | 128x128 | 3.2 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-16.png | 16x16 | 388 B | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-256.png | 256x256 | 8.3 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-32.png | 32x32 | 754 B | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-48.png | 48x48 | 1.1 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-512.png | 512x512 | 23.8 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-64.png | 64x64 | 1.5 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark.svg | vector (524x397 units) | 1.6 KB | EzChat glyph (monogram), dark scheme |
| monogram/ezchat-monogram-light-128.png | 128x128 | 4.4 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-16.png | 16x16 | 495 B | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-256.png | 256x256 | 10.5 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-32.png | 32x32 | 1004 B | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-48.png | 48x48 | 1.5 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-512.png | 512x512 | 35.5 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-64.png | 64x64 | 2.0 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light.svg | vector (524x397 units) | 1.6 KB | EzChat glyph (monogram), light scheme |
| monogram/ezchat-monogram-white-128.png | 128x128 | 1.4 KB | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-16.png | 16x16 | 247 B | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-256.png | 256x256 | 3.0 KB | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-32.png | 32x32 | 426 B | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-48.png | 48x48 | 595 B | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-512.png | 512x512 | 6.7 KB | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-64.png | 64x64 | 751 B | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white.svg | vector (524x397 units) | 1.6 KB | EzChat glyph (monogram), white scheme |
| monogram/eztech-monogram-black-128.png | 128x128 | 1.8 KB | EzTech glyph (monogram), black scheme, square transparent |
| monogram/eztech-monogram-black-16.png | 16x16 | 263 B | EzTech glyph (monogram), black scheme, square transparent |
| monogram/eztech-monogram-black-256.png | 256x256 | 3.7 KB | EzTech glyph (monogram), black scheme, square transparent |
| monogram/eztech-monogram-black-32.png | 32x32 | 448 B | EzTech glyph (monogram), black scheme, square transparent |
| monogram/eztech-monogram-black-48.png | 48x48 | 610 B | EzTech glyph (monogram), black scheme, square transparent |
| monogram/eztech-monogram-black-512.png | 512x512 | 8.1 KB | EzTech glyph (monogram), black scheme, square transparent |
| monogram/eztech-monogram-black-64.png | 64x64 | 903 B | EzTech glyph (monogram), black scheme, square transparent |
| monogram/eztech-monogram-black.svg | vector (374x374 units) | 2.7 KB | EzTech glyph (monogram), black scheme |
| monogram/eztech-monogram-dark-128.png | 128x128 | 3.4 KB | EzTech glyph (monogram), dark scheme, square transparent |
| monogram/eztech-monogram-dark-16.png | 16x16 | 431 B | EzTech glyph (monogram), dark scheme, square transparent |
| monogram/eztech-monogram-dark-256.png | 256x256 | 7.4 KB | EzTech glyph (monogram), dark scheme, square transparent |
| monogram/eztech-monogram-dark-32.png | 32x32 | 864 B | EzTech glyph (monogram), dark scheme, square transparent |
| monogram/eztech-monogram-dark-48.png | 48x48 | 1.2 KB | EzTech glyph (monogram), dark scheme, square transparent |
| monogram/eztech-monogram-dark-512.png | 512x512 | 17.8 KB | EzTech glyph (monogram), dark scheme, square transparent |
| monogram/eztech-monogram-dark-64.png | 64x64 | 1.7 KB | EzTech glyph (monogram), dark scheme, square transparent |
| monogram/eztech-monogram-dark.svg | vector (374x374 units) | 2.7 KB | EzTech glyph (monogram), dark scheme |
| monogram/eztech-monogram-light-128.png | 128x128 | 4.1 KB | EzTech glyph (monogram), light scheme, square transparent |
| monogram/eztech-monogram-light-16.png | 16x16 | 568 B | EzTech glyph (monogram), light scheme, square transparent |
| monogram/eztech-monogram-light-256.png | 256x256 | 8.8 KB | EzTech glyph (monogram), light scheme, square transparent |
| monogram/eztech-monogram-light-32.png | 32x32 | 1.1 KB | EzTech glyph (monogram), light scheme, square transparent |
| monogram/eztech-monogram-light-48.png | 48x48 | 1.5 KB | EzTech glyph (monogram), light scheme, square transparent |
| monogram/eztech-monogram-light-512.png | 512x512 | 21.8 KB | EzTech glyph (monogram), light scheme, square transparent |
| monogram/eztech-monogram-light-64.png | 64x64 | 2.2 KB | EzTech glyph (monogram), light scheme, square transparent |
| monogram/eztech-monogram-light.svg | vector (374x374 units) | 2.7 KB | EzTech glyph (monogram), light scheme |
| monogram/eztech-monogram-white-128.png | 128x128 | 1.8 KB | EzTech glyph (monogram), white scheme, square transparent |
| monogram/eztech-monogram-white-16.png | 16x16 | 268 B | EzTech glyph (monogram), white scheme, square transparent |
| monogram/eztech-monogram-white-256.png | 256x256 | 3.9 KB | EzTech glyph (monogram), white scheme, square transparent |
| monogram/eztech-monogram-white-32.png | 32x32 | 444 B | EzTech glyph (monogram), white scheme, square transparent |
| monogram/eztech-monogram-white-48.png | 48x48 | 616 B | EzTech glyph (monogram), white scheme, square transparent |
| monogram/eztech-monogram-white-512.png | 512x512 | 8.6 KB | EzTech glyph (monogram), white scheme, square transparent |
| monogram/eztech-monogram-white-64.png | 64x64 | 907 B | EzTech glyph (monogram), white scheme, square transparent |
| monogram/eztech-monogram-white.svg | vector (374x374 units) | 2.7 KB | EzTech glyph (monogram), white scheme |

### EzBizi app icons

| File | Pixels | Bytes | Use |
|---|---|---|---|
| apps/ezbizi/android/play-icon-512.png | 512x512 (no alpha) | 24.8 KB | EzBizi Google Play store icon (512, full square; Play applies the mask) |
| apps/ezbizi/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 341 B | Adaptive icon definition (background + foreground + monochrome) |
| apps/ezbizi/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 2.5 KB | EzBizi Android legacy launcher icon |
| apps/ezbizi/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.4 KB | EzBizi Android adaptive background |
| apps/ezbizi/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 1.8 KB | EzBizi Android adaptive foreground (108dp, mark inside 66% safe zone) |
| apps/ezbizi/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.6 KB | EzBizi Android 13+ themed-icon monochrome layer |
| apps/ezbizi/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.7 KB | EzBizi Android legacy launcher icon |
| apps/ezbizi/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.7 KB | EzBizi Android adaptive background |
| apps/ezbizi/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 1.2 KB | EzBizi Android adaptive foreground (108dp, mark inside 66% safe zone) |
| apps/ezbizi/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 1.1 KB | EzBizi Android 13+ themed-icon monochrome layer |
| apps/ezbizi/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 3.3 KB | EzBizi Android legacy launcher icon |
| apps/ezbizi/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.5 KB | EzBizi Android adaptive background |
| apps/ezbizi/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 2.4 KB | EzBizi Android adaptive foreground (108dp, mark inside 66% safe zone) |
| apps/ezbizi/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 2.2 KB | EzBizi Android 13+ themed-icon monochrome layer |
| apps/ezbizi/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 5.0 KB | EzBizi Android legacy launcher icon |
| apps/ezbizi/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 5.5 KB | EzBizi Android adaptive background |
| apps/ezbizi/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 3.7 KB | EzBizi Android adaptive foreground (108dp, mark inside 66% safe zone) |
| apps/ezbizi/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 3.4 KB | EzBizi Android 13+ themed-icon monochrome layer |
| apps/ezbizi/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 6.7 KB | EzBizi Android legacy launcher icon |
| apps/ezbizi/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 8.1 KB | EzBizi Android adaptive background |
| apps/ezbizi/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 5.2 KB | EzBizi Android adaptive foreground (108dp, mark inside 66% safe zone) |
| apps/ezbizi/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 4.8 KB | EzBizi Android 13+ themed-icon monochrome layer |
| apps/ezbizi/android/res/values/ic_launcher_background.xml |  | 125 B | Fallback flat background colour (gradient midpoint) |
| apps/ezbizi/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 70.9 KB | EzBizi iOS 18 default appearance (no alpha) |
| apps/ezbizi/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 17.9 KB | EzBizi iOS 18 dark appearance (transparent bg, light glyph) |
| apps/ezbizi/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 17.9 KB | EzBizi iOS 18 tinted appearance (grayscale, transparent bg) |
| apps/ezbizi/ios/AppIcon-ios18.appiconset/Contents.json |  | 752 B | Xcode 16+ single-size icon set with dark + tinted appearances |
| apps/ezbizi/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 70.9 KB | EzBizi iOS app icon, App Store marketing, no alpha |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 652 B | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.2 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.9 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 897 B | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.9 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 2.9 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.2 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 2.6 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 4.1 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 4.1 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 5.9 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 2.6 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 5.0 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 5.5 KB | EzBizi iOS app icon |
| apps/ezbizi/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/ezbizi/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 4.9 KB | EzBizi iOS launch image (1x) |
| apps/ezbizi/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 10.1 KB | EzBizi iOS launch image (2x) |
| apps/ezbizi/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 17.0 KB | EzBizi iOS launch image (3x) |
| apps/ezbizi/light/android/play-icon-512.png | 512x512 (no alpha) | 9.9 KB | EzBizi Google Play store icon (light mode) (512, full square; Play applies the mask) |
| apps/ezbizi/light/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 272 B | Adaptive icon definition (background + foreground) |
| apps/ezbizi/light/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 1.3 KB | EzBizi Android legacy launcher icon (light mode) |
| apps/ezbizi/light/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 318 B | EzBizi Android adaptive background (light mode) |
| apps/ezbizi/light/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 1.8 KB | EzBizi Android adaptive foreground (light mode) (108dp, mark inside 66% safe zone) |
| apps/ezbizi/light/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 849 B | EzBizi Android legacy launcher icon (light mode) |
| apps/ezbizi/light/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 212 B | EzBizi Android adaptive background (light mode) |
| apps/ezbizi/light/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 1.2 KB | EzBizi Android adaptive foreground (light mode) (108dp, mark inside 66% safe zone) |
| apps/ezbizi/light/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 1.7 KB | EzBizi Android legacy launcher icon (light mode) |
| apps/ezbizi/light/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 462 B | EzBizi Android adaptive background (light mode) |
| apps/ezbizi/light/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 2.4 KB | EzBizi Android adaptive foreground (light mode) (108dp, mark inside 66% safe zone) |
| apps/ezbizi/light/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 2.5 KB | EzBizi Android legacy launcher icon (light mode) |
| apps/ezbizi/light/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 755 B | EzBizi Android adaptive background (light mode) |
| apps/ezbizi/light/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 3.6 KB | EzBizi Android adaptive foreground (light mode) (108dp, mark inside 66% safe zone) |
| apps/ezbizi/light/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 3.6 KB | EzBizi Android legacy launcher icon (light mode) |
| apps/ezbizi/light/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 1.1 KB | EzBizi Android adaptive background (light mode) |
| apps/ezbizi/light/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 5.1 KB | EzBizi Android adaptive foreground (light mode) (108dp, mark inside 66% safe zone) |
| apps/ezbizi/light/android/res/values/ic_launcher_background.xml |  | 125 B | Fallback flat background colour (gradient midpoint) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 21.3 KB | EzBizi iOS app icon (light mode), App Store marketing, no alpha |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 347 B | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 631 B | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 915 B | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 443 B | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 899 B | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 1.5 KB | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 631 B | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 1.4 KB | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 2.0 KB | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 2.0 KB | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 2.9 KB | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 1.3 KB | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 2.5 KB | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 2.8 KB | EzBizi iOS app icon (light mode) |
| apps/ezbizi/light/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezbizi/light/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 44.0 KB | EzBizi macOS app icon (light mode) (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/light/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 3.5 KB | EzBizi macOS app icon (light mode) (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/light/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 399 B | EzBizi macOS app icon (light mode) (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/light/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 8.0 KB | EzBizi macOS app icon (light mode) (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/light/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 765 B | EzBizi macOS app icon (light mode) (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/light/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 17.8 KB | EzBizi macOS app icon (light mode) (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/light/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 1.3 KB | EzBizi macOS app icon (light mode) (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/light/macos/AppIcon.icns | icns 16-1024 | 103.7 KB | EzBizi macOS .icns (light mode) (16-1024, for DMG/installer) |
| apps/ezbizi/light/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 106.4 KB | EzBizi Windows app icon (light mode) (16,24,32,48,64,128,256), drop-in for client/windows/runner/resources/app_icon.ico |
| apps/ezbizi/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 66.8 KB | EzBizi macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 4.3 KB | EzBizi macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 617 B | EzBizi macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 9.5 KB | EzBizi macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.2 KB | EzBizi macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 23.2 KB | EzBizi macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 1.8 KB | EzBizi macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezbizi/macos/AppIcon.icns | icns 16-1024 | 142.9 KB | EzBizi macOS .icns (16-1024, for DMG/installer) |
| apps/ezbizi/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 110.9 KB | EzBizi Windows app icon (16,24,32,48,64,128,256), drop-in for client/windows/runner/resources/app_icon.ico |

### EzChat app icons

| File | Pixels | Bytes | Use |
|---|---|---|---|
| apps/ezchat/android/play-icon-512.png | 512x512 (no alpha) | 72.4 KB | EzChat Google Play store icon |
| apps/ezchat/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 335 B | Adaptive icon definition |
| apps/ezchat/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 2.5 KB | EzChat Android legacy launcher icon |
| apps/ezchat/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.3 KB | EzChat Android adaptive background |
| apps/ezchat/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 6.3 KB | EzChat Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/ezchat/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.0 KB | EzChat Android 13+ themed-icon monochrome layer (glyph) |
| apps/ezchat/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.4 KB | EzChat Android legacy launcher icon |
| apps/ezchat/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.6 KB | EzChat Android adaptive background |
| apps/ezchat/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 3.2 KB | EzChat Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/ezchat/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 659 B | EzChat Android 13+ themed-icon monochrome layer (glyph) |
| apps/ezchat/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 3.5 KB | EzChat Android legacy launcher icon |
| apps/ezchat/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.4 KB | EzChat Android adaptive background |
| apps/ezchat/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 9.4 KB | EzChat Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/ezchat/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 1.3 KB | EzChat Android 13+ themed-icon monochrome layer (glyph) |
| apps/ezchat/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 5.2 KB | EzChat Android legacy launcher icon |
| apps/ezchat/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 5.5 KB | EzChat Android adaptive background |
| apps/ezchat/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 16.6 KB | EzChat Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/ezchat/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 2.1 KB | EzChat Android 13+ themed-icon monochrome layer (glyph) |
| apps/ezchat/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 18.4 KB | EzChat Android legacy launcher icon |
| apps/ezchat/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 8.0 KB | EzChat Android adaptive background |
| apps/ezchat/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 25.7 KB | EzChat Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/ezchat/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 2.9 KB | EzChat Android 13+ themed-icon monochrome layer (glyph) |
| apps/ezchat/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezchat/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 200.0 KB | EzChat iOS 18 default appearance (no alpha) |
| apps/ezchat/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 136.8 KB | EzChat iOS 18 dark appearance (transparent background) |
| apps/ezchat/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 81.9 KB | EzChat iOS 18 tinted appearance (grayscale of the dark one) |
| apps/ezchat/ios/AppIcon-ios18.appiconset/Contents.json |  | 714 B | Xcode 16+ single-size icon set with dark + tinted |
| apps/ezchat/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 200.0 KB | EzChat iOS app icon, App Store marketing, no alpha |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 573 B | EzChat iOS app icon (glyph only) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.2 KB | EzChat iOS app icon (glyph only) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.8 KB | EzChat iOS app icon (glyph only) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 899 B | EzChat iOS app icon (glyph only) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.8 KB | EzChat iOS app icon (glyph only) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 3.2 KB | EzChat iOS app icon (glyph + name) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.2 KB | EzChat iOS app icon (glyph only) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 2.8 KB | EzChat iOS app icon (glyph + name) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 4.2 KB | EzChat iOS app icon (glyph + name) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 4.2 KB | EzChat iOS app icon (glyph + name) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 16.9 KB | EzChat iOS app icon |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 2.7 KB | EzChat iOS app icon (glyph + name) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 5.4 KB | EzChat iOS app icon (glyph + name) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 6.0 KB | EzChat iOS app icon (glyph + name) |
| apps/ezchat/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/ezchat/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 4.9 KB | EzChat iOS launch image |
| apps/ezchat/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 24.9 KB | EzChat iOS launch image |
| apps/ezchat/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 45.1 KB | EzChat iOS launch image |
| apps/ezchat/light/android/play-icon-512.png | 512x512 (no alpha) | 37.1 KB | EzChat Google Play store icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 267 B | Adaptive icon definition |
| apps/ezchat/light/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 1.7 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 318 B | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 5.0 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 899 B | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 212 B | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 2.7 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 2.4 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 462 B | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 7.5 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 3.6 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 755 B | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 13.2 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 10.3 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 1.1 KB | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 20.3 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezchat/light/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 99.6 KB | EzChat iOS app icon (light mode, white background), App Store marketing, no alpha |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 343 B | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 750 B | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.1 KB | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 522 B | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.1 KB | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 2.2 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 750 B | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 1.9 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 2.9 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 2.9 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 9.6 KB | EzChat iOS app icon (light mode, white background) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 1.8 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 3.8 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 4.3 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 102.3 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 4.4 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 372 B | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 15.1 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 744 B | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 38.6 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 1.6 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.icns | icns 16-1024 | 219.0 KB | EzChat macOS .icns (light mode, white background) (16-1024) |
| apps/ezchat/light/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 115.4 KB | EzChat Windows app icon (light mode, white background) (16-256; glyph only to 64, glyph + name at 128, full at 256) |
| apps/ezchat/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 194.7 KB | EzChat macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 5.2 KB | EzChat macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 571 B | EzChat macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 23.0 KB | EzChat macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.1 KB | EzChat macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 61.5 KB | EzChat macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 2.1 KB | EzChat macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/ezchat/macos/AppIcon.icns | icns 16-1024 | 375.7 KB | EzChat macOS .icns (16-1024) |
| apps/ezchat/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 127.3 KB | EzChat Windows app icon (16-256; glyph only to 64, glyph + name at 128, full at 256) |

### EzTech app icons

| File | Pixels | Bytes | Use |
|---|---|---|---|
| apps/eztech/android/play-icon-512.png | 512x512 (no alpha) | 78.5 KB | EzTech Google Play store icon |
| apps/eztech/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 335 B | Adaptive icon definition |
| apps/eztech/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 2.7 KB | EzTech Android legacy launcher icon |
| apps/eztech/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.6 KB | EzTech Android adaptive background |
| apps/eztech/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 6.8 KB | EzTech Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/eztech/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.2 KB | EzTech Android 13+ themed-icon monochrome layer (glyph) |
| apps/eztech/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.6 KB | EzTech Android legacy launcher icon |
| apps/eztech/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.9 KB | EzTech Android adaptive background |
| apps/eztech/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 3.5 KB | EzTech Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/eztech/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 774 B | EzTech Android 13+ themed-icon monochrome layer (glyph) |
| apps/eztech/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 3.8 KB | EzTech Android legacy launcher icon |
| apps/eztech/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.8 KB | EzTech Android adaptive background |
| apps/eztech/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 10.2 KB | EzTech Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/eztech/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 1.7 KB | EzTech Android 13+ themed-icon monochrome layer (glyph) |
| apps/eztech/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 5.5 KB | EzTech Android legacy launcher icon |
| apps/eztech/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 5.9 KB | EzTech Android adaptive background |
| apps/eztech/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 17.8 KB | EzTech Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/eztech/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 2.6 KB | EzTech Android 13+ themed-icon monochrome layer (glyph) |
| apps/eztech/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 21.0 KB | EzTech Android legacy launcher icon |
| apps/eztech/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 8.8 KB | EzTech Android adaptive background |
| apps/eztech/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 27.2 KB | EzTech Android adaptive foreground (108dp, inside the 66% safe zone) |
| apps/eztech/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 3.8 KB | EzTech Android 13+ themed-icon monochrome layer (glyph) |
| apps/eztech/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/eztech/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 208.8 KB | EzTech iOS 18 default appearance (no alpha) |
| apps/eztech/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 144.4 KB | EzTech iOS 18 dark appearance (transparent background) |
| apps/eztech/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 93.6 KB | EzTech iOS 18 tinted appearance (grayscale of the dark one) |
| apps/eztech/ios/AppIcon-ios18.appiconset/Contents.json |  | 714 B | Xcode 16+ single-size icon set with dark + tinted |
| apps/eztech/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 208.8 KB | EzTech iOS app icon, App Store marketing, no alpha |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 603 B | EzTech iOS app icon (glyph only) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.3 KB | EzTech iOS app icon (glyph only) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 2.0 KB | EzTech iOS app icon (glyph only) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 998 B | EzTech iOS app icon (glyph only) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 2.1 KB | EzTech iOS app icon (glyph only) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 3.4 KB | EzTech iOS app icon (glyph + name) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.3 KB | EzTech iOS app icon (glyph only) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 3.1 KB | EzTech iOS app icon (glyph + name) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 4.5 KB | EzTech iOS app icon (glyph + name) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 4.5 KB | EzTech iOS app icon (glyph + name) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 18.9 KB | EzTech iOS app icon |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 2.9 KB | EzTech iOS app icon (glyph + name) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 5.7 KB | EzTech iOS app icon (glyph + name) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 6.1 KB | EzTech iOS app icon (glyph + name) |
| apps/eztech/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/eztech/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 5.2 KB | EzTech iOS launch image |
| apps/eztech/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 28.2 KB | EzTech iOS launch image |
| apps/eztech/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 49.4 KB | EzTech iOS launch image |
| apps/eztech/light/android/play-icon-512.png | 512x512 (no alpha) | 35.6 KB | EzTech Google Play store icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 267 B | Adaptive icon definition |
| apps/eztech/light/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 1.6 KB | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 318 B | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 5.4 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 921 B | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 212 B | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 2.9 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 2.3 KB | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 462 B | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 7.8 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 3.3 KB | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 755 B | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 13.4 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 10.1 KB | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 1.1 KB | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 20.3 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/eztech/light/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 88.2 KB | EzTech iOS app icon (light mode, white background), App Store marketing, no alpha |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 333 B | EzTech iOS app icon (light mode, white background) (glyph only) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 703 B | EzTech iOS app icon (light mode, white background) (glyph only) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1017 B | EzTech iOS app icon (light mode, white background) (glyph only) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 543 B | EzTech iOS app icon (light mode, white background) (glyph only) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.1 KB | EzTech iOS app icon (light mode, white background) (glyph only) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 2.0 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 703 B | EzTech iOS app icon (light mode, white background) (glyph only) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 1.8 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 2.7 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 2.7 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 9.5 KB | EzTech iOS app icon (light mode, white background) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 1.7 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 3.4 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 3.8 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 105.2 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 4.3 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 382 B | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 14.7 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 804 B | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 36.9 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 1.6 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.icns | icns 16-1024 | 217.9 KB | EzTech macOS .icns (light mode, white background) (16-1024) |
| apps/eztech/light/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 114.8 KB | EzTech Windows app icon (light mode, white background) (16-256; glyph only to 64, glyph + name at 128, full at 256) |
| apps/eztech/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 188.8 KB | EzTech macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 5.1 KB | EzTech macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 622 B | EzTech macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 23.2 KB | EzTech macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.2 KB | EzTech macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 59.5 KB | EzTech macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 2.2 KB | EzTech macOS app icon (Apple template: 824 body, margin, shadow) |
| apps/eztech/macos/AppIcon.icns | icns 16-1024 | 367.0 KB | EzTech macOS .icns (16-1024) |
| apps/eztech/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 130.1 KB | EzTech Windows app icon (16-256; glyph only to 64, glyph + name at 128, full at 256) |

### Drop-ins for client/android (flavoured launcher names)

| File | Pixels | Bytes | Use |
|---|---|---|---|
| client-dropin/android/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 2.5 KB | EzBizi drop-in for client/android/app/src/main/res/mipmap-hdpi/ic_launcher.png |
| client-dropin/android/mipmap-hdpi/ic_launcher_ezchat.png | 72x72 (no alpha) | 2.5 KB | EzChat drop-in for client/android/app/src/main/res/mipmap-hdpi/ic_launcher_ezchat.png |
| client-dropin/android/mipmap-hdpi/ic_launcher_eztech.png | 72x72 (no alpha) | 2.7 KB | EzTech drop-in for client/android/app/src/main/res/mipmap-hdpi/ic_launcher_eztech.png |
| client-dropin/android/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.7 KB | EzBizi drop-in for client/android/app/src/main/res/mipmap-mdpi/ic_launcher.png |
| client-dropin/android/mipmap-mdpi/ic_launcher_ezchat.png | 48x48 (no alpha) | 1.4 KB | EzChat drop-in for client/android/app/src/main/res/mipmap-mdpi/ic_launcher_ezchat.png |
| client-dropin/android/mipmap-mdpi/ic_launcher_eztech.png | 48x48 (no alpha) | 1.6 KB | EzTech drop-in for client/android/app/src/main/res/mipmap-mdpi/ic_launcher_eztech.png |
| client-dropin/android/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 3.3 KB | EzBizi drop-in for client/android/app/src/main/res/mipmap-xhdpi/ic_launcher.png |
| client-dropin/android/mipmap-xhdpi/ic_launcher_ezchat.png | 96x96 (no alpha) | 3.5 KB | EzChat drop-in for client/android/app/src/main/res/mipmap-xhdpi/ic_launcher_ezchat.png |
| client-dropin/android/mipmap-xhdpi/ic_launcher_eztech.png | 96x96 (no alpha) | 3.8 KB | EzTech drop-in for client/android/app/src/main/res/mipmap-xhdpi/ic_launcher_eztech.png |
| client-dropin/android/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 5.0 KB | EzBizi drop-in for client/android/app/src/main/res/mipmap-xxhdpi/ic_launcher.png |
| client-dropin/android/mipmap-xxhdpi/ic_launcher_ezchat.png | 144x144 (no alpha) | 5.2 KB | EzChat drop-in for client/android/app/src/main/res/mipmap-xxhdpi/ic_launcher_ezchat.png |
| client-dropin/android/mipmap-xxhdpi/ic_launcher_eztech.png | 144x144 (no alpha) | 5.5 KB | EzTech drop-in for client/android/app/src/main/res/mipmap-xxhdpi/ic_launcher_eztech.png |
| client-dropin/android/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 6.7 KB | EzBizi drop-in for client/android/app/src/main/res/mipmap-xxxhdpi/ic_launcher.png |
| client-dropin/android/mipmap-xxxhdpi/ic_launcher_ezchat.png | 192x192 (no alpha) | 18.4 KB | EzChat drop-in for client/android/app/src/main/res/mipmap-xxxhdpi/ic_launcher_ezchat.png |
| client-dropin/android/mipmap-xxxhdpi/ic_launcher_eztech.png | 192x192 (no alpha) | 21.0 KB | EzTech drop-in for client/android/app/src/main/res/mipmap-xxxhdpi/ic_launcher_eztech.png |

### Web

| File | Pixels | Bytes | Use |
|---|---|---|---|
| web/apple-touch-icon.png | 180x180 (no alpha) | 5.9 KB | iOS home-screen bookmark icon (180, opaque) |
| web/favicon-32.png | 32x32 | 1.2 KB | PNG favicon 32 (<link rel=icon sizes=32x32>) |
| web/favicon.ico | ico 16/32/48 | 14.7 KB | Browser favicon (16/32/48), drop-in for client/web and site root |
| web/favicon.png | 64x64 | 2.4 KB | Drop-in for client/web/favicon.png (64) |
| web/favicon.svg | vector (64x64 units) | 1.8 KB | Scalable SVG favicon |
| web/icons/Icon-192.png | 192x192 | 7.7 KB | PWA icon "any" 192, drop-in for client/web/icons |
| web/icons/Icon-512.png | 512x512 | 30.9 KB | PWA icon "any" 512, drop-in for client/web/icons |
| web/icons/Icon-maskable-192.png | 192x192 (no alpha) | 6.2 KB | PWA maskable 192 (full bleed, mark inside 80% safe circle) |
| web/icons/Icon-maskable-512.png | 512x512 (no alpha) | 23.8 KB | PWA maskable 512 (full bleed, mark inside 80% safe circle) |
| web/public/favicon.ico | ico 16/32/48 | 14.7 KB | Drop-in for public/favicon.ico (currently a 0-byte file) |
| web/safari-pinned-tab.svg | vector (707x549 units) | 1.5 KB | Safari pinned tab / mask-icon (one colour) |

### Integrations and stores

| File | Pixels | Bytes | Use |
|---|---|---|---|
| integrations/email/email-header-600-dark.png | 600x140 (no alpha) | 6.2 KB | Email header logo, dark (600x140) |
| integrations/email/email-header-600-dark@2x.png | 1200x280 (no alpha) | 14.1 KB | Email header logo, dark (1200x280, retina) |
| integrations/email/email-header-600-light.png | 600x140 (no alpha) | 6.1 KB | Email header logo, light (600x140) |
| integrations/email/email-header-600-light@2x.png | 1200x280 (no alpha) | 13.9 KB | Email header logo, light (1200x280, retina) |
| integrations/google-consent-logo-120.png | 120x120 (no alpha) | 4.3 KB | Google OAuth consent screen logo (square 120x120, opaque) |
| integrations/logo-oauth-120.png | 120x120 | 5.1 KB | OAuth consent logo 120 (drop-in for assets/logo/logo-oauth-120.png) |
| integrations/marketplace/banner-220x140.png | 220x140 (no alpha) | 11.8 KB | Marketplace banner 220x140 (drop-in for assets/marketplace/banner-220x140.png) |
| integrations/marketplace/icon-128.png | 128x128 | 5.1 KB | Marketplace listing icon 128 (drop-in for assets/marketplace/icon-128.png) |
| integrations/marketplace/icon-32.png | 32x32 | 1.2 KB | Marketplace listing icon 32 (drop-in for assets/marketplace/icon-32.png) |
| integrations/marketplace/icon-48.png | 48x48 | 1.8 KB | Marketplace listing icon 48 (drop-in for assets/marketplace/icon-48.png) |
| integrations/marketplace/icon-96.png | 96x96 | 3.9 KB | Marketplace listing icon 96 (drop-in for assets/marketplace/icon-96.png) |
| integrations/meta-app-icon-1024.png | 1024x1024 (no alpha) | 70.9 KB | Meta (Facebook) developer app icon 1024 |
| integrations/play-feature-graphic/ezbizi-feature-1024x500-dark.png | 1024x500 (no alpha) | 113.4 KB | EzBizi Google Play feature graphic (dark) |
| integrations/play-feature-graphic/ezbizi-feature-1024x500-light.png | 1024x500 (no alpha) | 21.3 KB | EzBizi Google Play feature graphic (light) |
| integrations/play-feature-graphic/ezchat-feature-1024x500-dark.png | 1024x500 (no alpha) | 133.8 KB | EzChat Google Play feature graphic (dark) |
| integrations/play-feature-graphic/ezchat-feature-1024x500-light.png | 1024x500 (no alpha) | 40.3 KB | EzChat Google Play feature graphic (light) |
| integrations/play-feature-graphic/eztech-feature-1024x500-dark.png | 1024x500 (no alpha) | 159.4 KB | EzTech Google Play feature graphic (dark) |
| integrations/play-feature-graphic/eztech-feature-1024x500-light.png | 1024x500 (no alpha) | 37.3 KB | EzTech Google Play feature graphic (light) |
| integrations/social/ezbizi-avatar-400-dark.png | 400x400 (no alpha) | 14.8 KB | EzBizi social profile avatar 400 (dark; mark inside the circle crop) |
| integrations/social/ezbizi-avatar-400-light.png | 400x400 (no alpha) | 6.7 KB | EzBizi social profile avatar 400 (light; mark inside the circle crop) |
| integrations/social/ezchat-avatar-400-dark.png | 400x400 (no alpha) | 41.7 KB | EzChat social profile avatar 400 (dark; inside the circle crop) |
| integrations/social/ezchat-avatar-400-light.png | 400x400 (no alpha) | 22.3 KB | EzChat social profile avatar 400 (light; inside the circle crop) |
| integrations/social/eztech-avatar-400-dark.png | 400x400 (no alpha) | 45.4 KB | EzTech social profile avatar 400 (dark; inside the circle crop) |
| integrations/social/eztech-avatar-400-light.png | 400x400 (no alpha) | 21.0 KB | EzTech social profile avatar 400 (light; inside the circle crop) |
| integrations/stripe-icon-512.png | 512x512 (no alpha) | 26.3 KB | Stripe Connect branding icon (square, >=128) |
| integrations/stripe-logo-1200x400.png | 1200x400 (no alpha) | 21.0 KB | Stripe Connect branding logo (light, white bg) |

### Website (WordPress)

| File | Pixels | Bytes | Use |
|---|---|---|---|
| website/header-logo-dark.svg | vector (1555x569 units) | 4.0 KB | WordPress header logo for dark header |
| website/header-logo-dark@2x.png | 328x120 | 5.5 KB | WordPress header logo dark, 2x for a 60 px tall header |
| website/header-logo-light.svg | vector (1555x569 units) | 4.0 KB | WordPress header logo for light header |
| website/header-logo-light@2x.png | 328x120 | 5.4 KB | WordPress header logo light, 2x for a 60 px tall header |
| website/og-1200x630.png | 1200x630 (no alpha) | 44.9 KB | Social share image (og:image) for www.ezbizi.com; live as /og.png since 2026-12-02 |
| website/site-icon-512.png | 512x512 (no alpha) | 25.9 KB | WordPress Site Icon (square 512; WP makes favicons from it) |
| website/site-logo.svg | vector (1525x539 units) | 4.0 KB | WordPress Site Logo (Appearance > Customize > Site Identity), light |
| website/site-logo@2x.png | 1200x424 | 23.8 KB | WordPress Site Logo, 2x PNG (light) |

### Source

| File | Pixels | Bytes | Use |
|---|---|---|---|
| source/ezbizi-apple.svg | vector | 4.9 KB | Jose's vector master (2001x2001), unchanged. Every letter in the kit comes from these paths |

### Build scripts

| File | Pixels | Bytes | Use |
|---|---|---|---|
| _build/apps.js |  | 9.8 KB | EzChat/EzTech (and EzCall/EzClient) U1 system: palettes, glyphs, name letters, compositions |
| _build/brand-kit.html |  | 14.0 KB | Brand kit page (added by another session) |
| _build/build.js |  | 22.5 KB | Generator: node _build/build.js g1 g2 g3 g4ezbizi g4ezchat g4eztech g5 g6 g7 g8 (needs node 22+ and Chromium; set CHROME=path) |
| _build/cdp.js |  | 2.5 KB | Headless Chromium renderer over DevTools protocol |
| _build/fullset.js |  | 13.3 KB | Generator for an app full U1 set: node _build/fullset.js ezchat:A eztech:A |
| _build/glyphs.js |  | 5.6 KB | Glyph library: original EzBizi paths + constructed Chat/Tech letters |
| _build/ideas2.js |  | 17.2 KB | Glyph helpers used by apps.js (bubble, masks, By EzBizi block) |
| _build/ideas3.js |  | 6.8 KB | Layout helpers used by apps.js |
| _build/ideas5.js |  | 7.0 KB | Upright gear and drop-shadow helpers used by apps.js |
| _build/manifest.json |  | 93.0 KB | Per-file use notes (source of this README) |
| _build/mark.js |  | 2.6 KB | Colour schemes, placement, gradient |
| _build/path.js |  | 2.7 KB | SVG path parser/bbox |
| _build/png.js |  | 2.7 KB | PNG decode/encode (no dependencies) |

### Top level

| File | Pixels | Bytes | Use |
|---|---|---|---|
| overview.png | 1800x1607 (no alpha) | 457.3 KB | Overview contact sheet of the whole kit |
