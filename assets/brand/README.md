# EzBizi brand kit

Built 2026-12-03 from Jose's vector master `source/ezbizi-apple.svg`. Every EzBizi letter, the i-dots and the arrow are the master's own paths, never redrawn. PNGs are rendered from SVG by headless Chromium at exact pixel size; every size below was read back from the file.

![overview](overview.png)

## Colours

| Role | Value |
|---|---|
| EzBizi accent ("Ez", i-dots) | `#00AEEF` |
| EzChat background gradient | `#00733F` -> `#008E51` -> `#0AA064`; "Ez" `#00703D` |
| EzTech background gradient | `#9E0713` -> `#C90D1D` -> `#DA2F3C`; "Ez" `#E3101F` |
| EzClient background gradient | `#B23A06` -> `#DD5A0A` -> `#F07A1C`; "Ez" and i-dot `#F26A0C` |
| EzCall background gradient | `#3F1585` -> `#5B21B6` -> `#7334D6`; "Ez" `#7C3AED` |
| "Chat" / "Tech" / "Call" / "Client" | white on the icons and dark logos; ink `#0D151D` on the light-mode (white background) variants |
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

## App icons and web icons, round 12 (Jose 12-03) - current

Every app icon is now built like the EzBizi icon: a near-black gradient of the app hue, the app's wordmark ("Ez" in the bright app colour - EzChat `#2BD687`, EzTech `#FF4655`, EzCall `#A78BFA`, EzClient `#FF9A3C` - and the name in white) at the EzBizi icon's scale, with the letters' ink box (no arrow, mark or glyph) centred exactly on the icon (512,512 at 1024; measured from pixels).

- **App icons = D3:** a faint glyph (bubble, gear, handset, house) at 48% of the icon and 22% opacity in the app colour, centred behind the wordmark, plus a small "By EzBizi" right-aligned under it. Used for iOS (`apps/<app>/ios`), Android legacy + adaptive (`apps/<app>/android`, `client-dropin`), macOS, Windows, launch images and the Play icon.
- **Web icons = B2:** the glyph as a small mark in the app colour where EzBizi has its arrow, and "By EzBizi" centred under the wordmark. Used for favicons, PWA Icon-192/512 + maskable and apple-touch-icon (`web/`, `apps/ezclient/web/`).
- **64 px and under, everywhere:** the "Ez" monogram in the app colour with the small mark in WHITE at its top right (EzBizi: "Ez" with its arrow).
- **EzBizi** follows the same centring rule (letters at 512,512, arrow kept relative to them); it has no "By EzBizi" line.
- Installed in the app: client/android mipmaps (ic_launcher, _ezchat, _eztech, _ezcall), client/ios and client/macos AppIcon sets, client/windows app_icon.ico, client/web favicon + icons, public/favicon.ico, client/assets/logo/app-icon-120.png, and assets/logo/{ezchat,eztech,ezcall} (companion builds).
- The `light/` folders under `apps/<app>/` are still the round-11 light-mode sets.
- Rebuild: `node _build/install12.js` (uses `_build/r12lib.js`).

## EzPay (Jose 12-03: payments, teal)

- EzPay is payments (Stripe-powered), a Settings tab that feels like its own thing. Built like the round-12 icons: near-black teal gradient, "Ez" in teal `#2DD4BF`, "Pay" in white, a coin with a check as the glyph ("P" and "y" are built on the EzBizi letter system).
- App-style icon = D3 (`apps/ezpay/`: iOS, Android, macOS, Windows, launch, Play); web = B2 (`apps/ezpay/web/`); 64 px and under = "Ez" with the small white coin.
- Horizontal wordmarks with the coin mark: `wordmark/ezpay-wordmark-h-{dark,light}.svg` (light uses `#0E9F8E`); Settings tab icon: `wordmark/ezpay-tab-24.svg` (one colour, currentColor).
- In the app: `client/assets/logo/` ezpay-wordmark-h-{dark,light}.svg, ezpay-tab-24.svg, app-tile-ezpay.png, ezpay-1024-d3.png, ezpay-1024-b2.png; theme tokens `EzBiziTheme.ezPayTeal` / `ezPayTealOnLight`.
- Rebuild: `node _build/installezpay.js`.

## EzChat and EzTech (round 11, superseded by round 12 for the icons)

- **Icon:** darker app-colour gradient (green, red); a large translucent glyph in the middle, white at 38% so the background shows through (EzChat: an upright chat bubble on a darker green; EzTech: an upright, geometric 8-tooth gear with a round centre hole); the name and "By EzBizi" sit fully inside the glyph's solid area (bubble body; inside the gear's tooth line, across the hole). "Ez" is a deep EzChat green on EzChat and a light red tint on EzTech; "Chat"/"Tech" are white (Jose 12-02); white "By" + the coloured EzBizi wordmark under it; soft drop shadows, no outlines. The same translucent look is used for the iOS 18 dark icon, Android adaptive foreground, macOS/Windows/launch tiles, logo files, avatars and Play graphics; the light-mode (white background) variants use a pale solid glyph.
- **Small sizes:** 180 px and up shows everything; under 180 px it is the white glyph plus the name (white "Ez" there, because it sits on the colour); 64 px and below is the white glyph only.
- **Letters:** "Chat"/"Tech" are built on the EzBizi letter system (same 20.9 degree slant, cap and x-height, stroke weights, corner rounding, spacing); the C is the master's E without its middle bar.
- **Logo files** (`wordmark/ezchat-*`, `wordmark/eztech-*`) are the same lockup without the icon square; **monogram files** are the glyph alone.
- **Generator:** `node _build/fullset.js ezchat:U eztech:A` rebuilds every EzChat/EzTech file in this kit.

## EzCall (Jose 12-02: purple, a standard phone icon)

- The glyph is the **Material Icons "call" handset** by Google, used under the **Apache License 2.0** (https://www.apache.org/licenses/LICENSE-2.0; source: Material Icons / Material Symbols, github.com/google/material-design-icons). Its 24x24 path is embedded in `_build/apps.js` (`MATERIAL_CALL`), scaled, upright and translucent like the other apps.
- A handset has no solid middle, so "EzCall" ("Ez" lavender, "Call" white) and "By EzBizi" sit in the open space inside the handset's curve, clear of every edge.
- Under 180 px: the white handset + the name; 64 px and below: the handset only.
- Full native set in `apps/ezcall/`, drop-ins `client-dropin/android/mipmap-*/ic_launcher_ezcall.png` (also written to client/android/app/src/main/res), and `assets/logo/ezcall/`.
- Rebuild: `node _build/fullset.js ezcall:M`.

## EzClient (approved by Jose 12-02: the house)

- Same system on an orange gradient: a translucent house with "EzClient" and "By EzBizi" centred on the whole house shape, inside it ("Ez" and the i-dot in a light orange tint) and "By EzBizi" under it; under 180 px the white house + name, 64 px and below the white house (with its door) only.
- EzClient is the customer web app (client.ezbizi.com), so its main files are `apps/ezclient/web/` (favicon .ico/.png/.svg, apple-touch-icon 180, PWA Icon-192/512 + maskable, same names as client/web/icons), the logo (`wordmark/ezclient-*`), the monogram, the social avatars and `integrations/email/ezclient-email-header-600-*`. The iOS/Android/macOS/Windows sets are there in case it becomes a store app; there are no client-dropin files for it.
- Rebuild: `NODROPIN=1 node _build/fullset.js ezclient:A && node _build/webset.js ezclient:A`.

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

## Files (943)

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
| wordmark/ezcall-wordmark-black-1024.png | 1024x1024 | 24.1 KB | EzCall logo (U1 lockup) one colour black, transparent |
| wordmark/ezcall-wordmark-black-2048.png | 2048x2048 | 60.2 KB | EzCall logo (U1 lockup) one colour black, transparent |
| wordmark/ezcall-wordmark-black-512.png | 512x512 | 10.4 KB | EzCall logo (U1 lockup) one colour black, transparent |
| wordmark/ezcall-wordmark-black.svg | vector (764x764 units) | 11.8 KB | EzCall logo (U1 lockup) one colour black |
| wordmark/ezcall-wordmark-dark-1024.png | 1024x1024 | 65.4 KB | EzCall logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezcall-wordmark-dark-2048.png | 2048x2048 | 161.4 KB | EzCall logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezcall-wordmark-dark-512.png | 512x512 | 26.1 KB | EzCall logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezcall-wordmark-dark.svg | vector (764x764 units) | 12.2 KB | EzCall logo (U1 lockup) for dark backgrounds |
| wordmark/ezcall-wordmark-h-dark.svg | vector | 3.8 KB |  |
| wordmark/ezcall-wordmark-h-light.svg | vector | 3.8 KB |  |
| wordmark/ezcall-wordmark-light-1024.png | 1024x1024 | 87.6 KB | EzCall logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezcall-wordmark-light-2048.png | 2048x2048 | 279.9 KB | EzCall logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezcall-wordmark-light-512.png | 512x512 | 26.2 KB | EzCall logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezcall-wordmark-light.svg | vector (764x764 units) | 12.2 KB | EzCall logo (U1 lockup) for light backgrounds |
| wordmark/ezcall-wordmark-white-1024.png | 1024x1024 | 28.6 KB | EzCall logo (U1 lockup) one colour white, transparent |
| wordmark/ezcall-wordmark-white-2048.png | 2048x2048 | 68.1 KB | EzCall logo (U1 lockup) one colour white, transparent |
| wordmark/ezcall-wordmark-white-512.png | 512x512 | 12.4 KB | EzCall logo (U1 lockup) one colour white, transparent |
| wordmark/ezcall-wordmark-white.svg | vector (764x764 units) | 11.8 KB | EzCall logo (U1 lockup) one colour white |
| wordmark/ezchat-wordmark-black-1024.png | 1024x943 | 23.8 KB | EzChat logo (U1 lockup) one colour black, transparent |
| wordmark/ezchat-wordmark-black-2048.png | 2048x1886 | 57.1 KB | EzChat logo (U1 lockup) one colour black, transparent |
| wordmark/ezchat-wordmark-black-512.png | 512x472 | 10.6 KB | EzChat logo (U1 lockup) one colour black, transparent |
| wordmark/ezchat-wordmark-black.svg | vector (784x722 units) | 12.6 KB | EzChat logo (U1 lockup) one colour black |
| wordmark/ezchat-wordmark-dark-1024.png | 1024x943 | 97.5 KB | EzChat logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezchat-wordmark-dark-2048.png | 2048x1886 | 266.2 KB | EzChat logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezchat-wordmark-dark-512.png | 512x472 | 36.9 KB | EzChat logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezchat-wordmark-dark.svg | vector (784x722 units) | 13.0 KB | EzChat logo (U1 lockup) for dark backgrounds |
| wordmark/ezchat-wordmark-h-dark.svg | vector | 5.0 KB |  |
| wordmark/ezchat-wordmark-h-light.svg | vector | 5.0 KB |  |
| wordmark/ezchat-wordmark-light-1024.png | 1024x943 | 175.1 KB | EzChat logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezchat-wordmark-light-2048.png | 2048x1886 | 612.4 KB | EzChat logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezchat-wordmark-light-512.png | 512x472 | 54.6 KB | EzChat logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezchat-wordmark-light.svg | vector (784x722 units) | 12.9 KB | EzChat logo (U1 lockup) for light backgrounds |
| wordmark/ezchat-wordmark-white-1024.png | 1024x943 | 25.9 KB | EzChat logo (U1 lockup) one colour white, transparent |
| wordmark/ezchat-wordmark-white-2048.png | 2048x1886 | 61.6 KB | EzChat logo (U1 lockup) one colour white, transparent |
| wordmark/ezchat-wordmark-white-512.png | 512x472 | 11.6 KB | EzChat logo (U1 lockup) one colour white, transparent |
| wordmark/ezchat-wordmark-white.svg | vector (784x722 units) | 12.6 KB | EzChat logo (U1 lockup) one colour white |
| wordmark/ezclient-wordmark-black-1024.png | 1024x997 | 22.4 KB | EzClient logo (U1 lockup) one colour black, transparent |
| wordmark/ezclient-wordmark-black-2048.png | 2048x1994 | 54.2 KB | EzClient logo (U1 lockup) one colour black, transparent |
| wordmark/ezclient-wordmark-black-512.png | 512x499 | 9.9 KB | EzClient logo (U1 lockup) one colour black, transparent |
| wordmark/ezclient-wordmark-black.svg | vector (764x744 units) | 13.3 KB | EzClient logo (U1 lockup) one colour black |
| wordmark/ezclient-wordmark-dark-1024.png | 1024x997 | 78.1 KB | EzClient logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezclient-wordmark-dark-2048.png | 2048x1994 | 210.9 KB | EzClient logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezclient-wordmark-dark-512.png | 512x499 | 30.0 KB | EzClient logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/ezclient-wordmark-dark.svg | vector (764x744 units) | 13.7 KB | EzClient logo (U1 lockup) for dark backgrounds |
| wordmark/ezclient-wordmark-light-1024.png | 1024x997 | 155.1 KB | EzClient logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezclient-wordmark-light-2048.png | 2048x1994 | 541.8 KB | EzClient logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezclient-wordmark-light-512.png | 512x499 | 42.7 KB | EzClient logo (U1 lockup) for light backgrounds, transparent |
| wordmark/ezclient-wordmark-light.svg | vector (764x744 units) | 13.7 KB | EzClient logo (U1 lockup) for light backgrounds |
| wordmark/ezclient-wordmark-white-1024.png | 1024x997 | 24.6 KB | EzClient logo (U1 lockup) one colour white, transparent |
| wordmark/ezclient-wordmark-white-2048.png | 2048x1994 | 58.3 KB | EzClient logo (U1 lockup) one colour white, transparent |
| wordmark/ezclient-wordmark-white-512.png | 512x499 | 10.9 KB | EzClient logo (U1 lockup) one colour white, transparent |
| wordmark/ezclient-wordmark-white.svg | vector (764x744 units) | 13.3 KB | EzClient logo (U1 lockup) one colour white |
| wordmark/ezpay-tab-24.svg | vector (24x24 units) | 1018 B | EzPay Settings tab icon, 24 px, currentColor |
| wordmark/ezpay-wordmark-h-dark.svg | vector (0x0 units) | 4.3 KB | EzPay horizontal wordmark, dark (coin mark top right) |
| wordmark/ezpay-wordmark-h-light.svg | vector (0x0 units) | 4.3 KB | EzPay horizontal wordmark, light (coin mark top right) |
| wordmark/eztech-wordmark-black-1024.png | 1024x1024 | 26.3 KB | EzTech logo (U1 lockup) one colour black, transparent |
| wordmark/eztech-wordmark-black-2048.png | 2048x2048 | 65.1 KB | EzTech logo (U1 lockup) one colour black, transparent |
| wordmark/eztech-wordmark-black-512.png | 512x512 | 11.5 KB | EzTech logo (U1 lockup) one colour black, transparent |
| wordmark/eztech-wordmark-black.svg | vector (764x764 units) | 14.1 KB | EzTech logo (U1 lockup) one colour black |
| wordmark/eztech-wordmark-dark-1024.png | 1024x1024 | 74.5 KB | EzTech logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/eztech-wordmark-dark-2048.png | 2048x2048 | 180.1 KB | EzTech logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/eztech-wordmark-dark-512.png | 512x512 | 29.5 KB | EzTech logo (U1 lockup) for dark backgrounds, transparent |
| wordmark/eztech-wordmark-dark.svg | vector (764x764 units) | 14.5 KB | EzTech logo (U1 lockup) for dark backgrounds |
| wordmark/eztech-wordmark-h-dark.svg | vector | 5.7 KB |  |
| wordmark/eztech-wordmark-h-light.svg | vector | 5.7 KB |  |
| wordmark/eztech-wordmark-light-1024.png | 1024x1023 | 129.0 KB | EzTech logo (U1 lockup) for light backgrounds, transparent |
| wordmark/eztech-wordmark-light-2048.png | 2048x2045 | 434.3 KB | EzTech logo (U1 lockup) for light backgrounds, transparent |
| wordmark/eztech-wordmark-light-512.png | 512x511 | 35.2 KB | EzTech logo (U1 lockup) for light backgrounds, transparent |
| wordmark/eztech-wordmark-light.svg | vector (765x764 units) | 14.5 KB | EzTech logo (U1 lockup) for light backgrounds |
| wordmark/eztech-wordmark-white-1024.png | 1024x1024 | 29.8 KB | EzTech logo (U1 lockup) one colour white, transparent |
| wordmark/eztech-wordmark-white-2048.png | 2048x2048 | 73.0 KB | EzTech logo (U1 lockup) one colour white, transparent |
| wordmark/eztech-wordmark-white-512.png | 512x512 | 12.9 KB | EzTech logo (U1 lockup) one colour white, transparent |
| wordmark/eztech-wordmark-white.svg | vector (764x764 units) | 14.1 KB | EzTech logo (U1 lockup) one colour white |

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
| monogram/ezcall-monogram-black-128.png | 128x128 | 1.4 KB | EzCall glyph (monogram), black scheme, square transparent |
| monogram/ezcall-monogram-black-16.png | 16x16 | 255 B | EzCall glyph (monogram), black scheme, square transparent |
| monogram/ezcall-monogram-black-256.png | 256x256 | 3.1 KB | EzCall glyph (monogram), black scheme, square transparent |
| monogram/ezcall-monogram-black-32.png | 32x32 | 423 B | EzCall glyph (monogram), black scheme, square transparent |
| monogram/ezcall-monogram-black-48.png | 48x48 | 583 B | EzCall glyph (monogram), black scheme, square transparent |
| monogram/ezcall-monogram-black-512.png | 512x512 | 6.8 KB | EzCall glyph (monogram), black scheme, square transparent |
| monogram/ezcall-monogram-black-64.png | 64x64 | 791 B | EzCall glyph (monogram), black scheme, square transparent |
| monogram/ezcall-monogram-black.svg | vector (428x428 units) | 867 B | EzCall glyph (monogram), black scheme |
| monogram/ezcall-monogram-dark-128.png | 128x128 | 2.8 KB | EzCall glyph (monogram), dark scheme, square transparent |
| monogram/ezcall-monogram-dark-16.png | 16x16 | 387 B | EzCall glyph (monogram), dark scheme, square transparent |
| monogram/ezcall-monogram-dark-256.png | 256x256 | 6.1 KB | EzCall glyph (monogram), dark scheme, square transparent |
| monogram/ezcall-monogram-dark-32.png | 32x32 | 730 B | EzCall glyph (monogram), dark scheme, square transparent |
| monogram/ezcall-monogram-dark-48.png | 48x48 | 1.1 KB | EzCall glyph (monogram), dark scheme, square transparent |
| monogram/ezcall-monogram-dark-512.png | 512x512 | 13.4 KB | EzCall glyph (monogram), dark scheme, square transparent |
| monogram/ezcall-monogram-dark-64.png | 64x64 | 1.5 KB | EzCall glyph (monogram), dark scheme, square transparent |
| monogram/ezcall-monogram-dark.svg | vector (428x428 units) | 867 B | EzCall glyph (monogram), dark scheme |
| monogram/ezcall-monogram-light-128.png | 128x128 | 3.7 KB | EzCall glyph (monogram), light scheme, square transparent |
| monogram/ezcall-monogram-light-16.png | 16x16 | 493 B | EzCall glyph (monogram), light scheme, square transparent |
| monogram/ezcall-monogram-light-256.png | 256x256 | 7.6 KB | EzCall glyph (monogram), light scheme, square transparent |
| monogram/ezcall-monogram-light-32.png | 32x32 | 1010 B | EzCall glyph (monogram), light scheme, square transparent |
| monogram/ezcall-monogram-light-48.png | 48x48 | 1.5 KB | EzCall glyph (monogram), light scheme, square transparent |
| monogram/ezcall-monogram-light-512.png | 512x512 | 16.8 KB | EzCall glyph (monogram), light scheme, square transparent |
| monogram/ezcall-monogram-light-64.png | 64x64 | 2.0 KB | EzCall glyph (monogram), light scheme, square transparent |
| monogram/ezcall-monogram-light.svg | vector (428x428 units) | 867 B | EzCall glyph (monogram), light scheme |
| monogram/ezcall-monogram-white-128.png | 128x128 | 1.5 KB | EzCall glyph (monogram), white scheme, square transparent |
| monogram/ezcall-monogram-white-16.png | 16x16 | 256 B | EzCall glyph (monogram), white scheme, square transparent |
| monogram/ezcall-monogram-white-256.png | 256x256 | 3.3 KB | EzCall glyph (monogram), white scheme, square transparent |
| monogram/ezcall-monogram-white-32.png | 32x32 | 427 B | EzCall glyph (monogram), white scheme, square transparent |
| monogram/ezcall-monogram-white-48.png | 48x48 | 590 B | EzCall glyph (monogram), white scheme, square transparent |
| monogram/ezcall-monogram-white-512.png | 512x512 | 7.3 KB | EzCall glyph (monogram), white scheme, square transparent |
| monogram/ezcall-monogram-white-64.png | 64x64 | 804 B | EzCall glyph (monogram), white scheme, square transparent |
| monogram/ezcall-monogram-white.svg | vector (428x428 units) | 867 B | EzCall glyph (monogram), white scheme |
| monogram/ezchat-monogram-black-128.png | 128x128 | 1.3 KB | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-16.png | 16x16 | 257 B | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-256.png | 256x256 | 2.8 KB | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-32.png | 32x32 | 444 B | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-48.png | 48x48 | 553 B | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-512.png | 512x512 | 6.3 KB | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black-64.png | 64x64 | 735 B | EzChat glyph (monogram), black scheme, square transparent |
| monogram/ezchat-monogram-black.svg | vector (429x397 units) | 1.4 KB | EzChat glyph (monogram), black scheme |
| monogram/ezchat-monogram-dark-128.png | 128x128 | 3.6 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-16.png | 16x16 | 422 B | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-256.png | 256x256 | 9.1 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-32.png | 32x32 | 916 B | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-48.png | 48x48 | 1.3 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-512.png | 512x512 | 23.1 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark-64.png | 64x64 | 1.8 KB | EzChat glyph (monogram), dark scheme, square transparent |
| monogram/ezchat-monogram-dark.svg | vector (429x397 units) | 1.4 KB | EzChat glyph (monogram), dark scheme |
| monogram/ezchat-monogram-light-128.png | 128x128 | 5.1 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-16.png | 16x16 | 585 B | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-256.png | 256x256 | 12.3 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-32.png | 32x32 | 1.1 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-48.png | 48x48 | 1.7 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-512.png | 512x512 | 31.6 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light-64.png | 64x64 | 2.3 KB | EzChat glyph (monogram), light scheme, square transparent |
| monogram/ezchat-monogram-light.svg | vector (429x397 units) | 1.4 KB | EzChat glyph (monogram), light scheme |
| monogram/ezchat-monogram-white-128.png | 128x128 | 1.3 KB | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-16.png | 16x16 | 256 B | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-256.png | 256x256 | 2.9 KB | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-32.png | 32x32 | 441 B | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-48.png | 48x48 | 553 B | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-512.png | 512x512 | 6.3 KB | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white-64.png | 64x64 | 730 B | EzChat glyph (monogram), white scheme, square transparent |
| monogram/ezchat-monogram-white.svg | vector (429x397 units) | 1.4 KB | EzChat glyph (monogram), white scheme |
| monogram/ezclient-monogram-black-128.png | 128x128 | 1.1 KB | EzClient glyph (monogram), black scheme, square transparent |
| monogram/ezclient-monogram-black-16.png | 16x16 | 225 B | EzClient glyph (monogram), black scheme, square transparent |
| monogram/ezclient-monogram-black-256.png | 256x256 | 2.3 KB | EzClient glyph (monogram), black scheme, square transparent |
| monogram/ezclient-monogram-black-32.png | 32x32 | 351 B | EzClient glyph (monogram), black scheme, square transparent |
| monogram/ezclient-monogram-black-48.png | 48x48 | 479 B | EzClient glyph (monogram), black scheme, square transparent |
| monogram/ezclient-monogram-black-512.png | 512x512 | 5.7 KB | EzClient glyph (monogram), black scheme, square transparent |
| monogram/ezclient-monogram-black-64.png | 64x64 | 614 B | EzClient glyph (monogram), black scheme, square transparent |
| monogram/ezclient-monogram-black.svg | vector (392x382 units) | 1.1 KB | EzClient glyph (monogram), black scheme |
| monogram/ezclient-monogram-dark-128.png | 128x128 | 3.0 KB | EzClient glyph (monogram), dark scheme, square transparent |
| monogram/ezclient-monogram-dark-16.png | 16x16 | 386 B | EzClient glyph (monogram), dark scheme, square transparent |
| monogram/ezclient-monogram-dark-256.png | 256x256 | 6.6 KB | EzClient glyph (monogram), dark scheme, square transparent |
| monogram/ezclient-monogram-dark-32.png | 32x32 | 743 B | EzClient glyph (monogram), dark scheme, square transparent |
| monogram/ezclient-monogram-dark-48.png | 48x48 | 1.1 KB | EzClient glyph (monogram), dark scheme, square transparent |
| monogram/ezclient-monogram-dark-512.png | 512x512 | 17.6 KB | EzClient glyph (monogram), dark scheme, square transparent |
| monogram/ezclient-monogram-dark-64.png | 64x64 | 1.4 KB | EzClient glyph (monogram), dark scheme, square transparent |
| monogram/ezclient-monogram-dark.svg | vector (392x382 units) | 1.1 KB | EzClient glyph (monogram), dark scheme |
| monogram/ezclient-monogram-light-128.png | 128x128 | 4.4 KB | EzClient glyph (monogram), light scheme, square transparent |
| monogram/ezclient-monogram-light-16.png | 16x16 | 567 B | EzClient glyph (monogram), light scheme, square transparent |
| monogram/ezclient-monogram-light-256.png | 256x256 | 9.9 KB | EzClient glyph (monogram), light scheme, square transparent |
| monogram/ezclient-monogram-light-32.png | 32x32 | 1.0 KB | EzClient glyph (monogram), light scheme, square transparent |
| monogram/ezclient-monogram-light-48.png | 48x48 | 1.6 KB | EzClient glyph (monogram), light scheme, square transparent |
| monogram/ezclient-monogram-light-512.png | 512x512 | 27.1 KB | EzClient glyph (monogram), light scheme, square transparent |
| monogram/ezclient-monogram-light-64.png | 64x64 | 2.1 KB | EzClient glyph (monogram), light scheme, square transparent |
| monogram/ezclient-monogram-light.svg | vector (392x382 units) | 1.1 KB | EzClient glyph (monogram), light scheme |
| monogram/ezclient-monogram-white-128.png | 128x128 | 1.1 KB | EzClient glyph (monogram), white scheme, square transparent |
| monogram/ezclient-monogram-white-16.png | 16x16 | 224 B | EzClient glyph (monogram), white scheme, square transparent |
| monogram/ezclient-monogram-white-256.png | 256x256 | 2.3 KB | EzClient glyph (monogram), white scheme, square transparent |
| monogram/ezclient-monogram-white-32.png | 32x32 | 341 B | EzClient glyph (monogram), white scheme, square transparent |
| monogram/ezclient-monogram-white-48.png | 48x48 | 453 B | EzClient glyph (monogram), white scheme, square transparent |
| monogram/ezclient-monogram-white-512.png | 512x512 | 5.8 KB | EzClient glyph (monogram), white scheme, square transparent |
| monogram/ezclient-monogram-white-64.png | 64x64 | 583 B | EzClient glyph (monogram), white scheme, square transparent |
| monogram/ezclient-monogram-white.svg | vector (392x382 units) | 1.1 KB | EzClient glyph (monogram), white scheme |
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
| apps/ezbizi/android/play-icon-512.png | 512x512 (no alpha) | 24.8 KB | EzBizi Google Play icon (round 12 D3) |
| apps/ezbizi/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 341 B | Adaptive icon definition (background + foreground + monochrome) |
| apps/ezbizi/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 2.5 KB | EzBizi Android launcher (round 12 D3) |
| apps/ezbizi/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.4 KB | EzBizi adaptive background |
| apps/ezbizi/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 1.5 KB | EzBizi adaptive foreground (round 12 D3, safe zone) |
| apps/ezbizi/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.2 KB | EzBizi themed-icon monochrome (letters) |
| apps/ezbizi/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.5 KB | EzBizi Android launcher (round 12 D3, monogram) |
| apps/ezbizi/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.7 KB | EzBizi adaptive background |
| apps/ezbizi/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 1.1 KB | EzBizi adaptive foreground (round 12 D3, safe zone) |
| apps/ezbizi/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 841 B | EzBizi themed-icon monochrome (letters) |
| apps/ezbizi/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 3.2 KB | EzBizi Android launcher (round 12 D3) |
| apps/ezbizi/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.5 KB | EzBizi adaptive background |
| apps/ezbizi/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 2.0 KB | EzBizi adaptive foreground (round 12 D3, safe zone) |
| apps/ezbizi/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 1.5 KB | EzBizi themed-icon monochrome (letters) |
| apps/ezbizi/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 4.6 KB | EzBizi Android launcher (round 12 D3) |
| apps/ezbizi/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 5.5 KB | EzBizi adaptive background |
| apps/ezbizi/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 3.2 KB | EzBizi adaptive foreground (round 12 D3, safe zone) |
| apps/ezbizi/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 2.5 KB | EzBizi themed-icon monochrome (letters) |
| apps/ezbizi/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 6.4 KB | EzBizi Android launcher (round 12 D3) |
| apps/ezbizi/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 8.1 KB | EzBizi adaptive background |
| apps/ezbizi/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 4.5 KB | EzBizi adaptive foreground (round 12 D3, safe zone) |
| apps/ezbizi/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 3.4 KB | EzBizi themed-icon monochrome (letters) |
| apps/ezbizi/android/res/values/ic_launcher_background.xml |  | 125 B | Fallback flat background colour (gradient midpoint) |
| apps/ezbizi/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 71.1 KB | EzBizi iOS 18 default (round 12 D3) |
| apps/ezbizi/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 18.4 KB | EzBizi iOS 18 dark (transparent) |
| apps/ezbizi/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 18.4 KB | EzBizi iOS 18 tinted (grayscale) |
| apps/ezbizi/ios/AppIcon-ios18.appiconset/Contents.json |  | 752 B | Xcode 16+ single-size icon set with dark + tinted appearances |
| apps/ezbizi/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 71.1 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 671 B | EzBizi iOS app icon (round 12 D3, monogram) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.3 KB | EzBizi iOS app icon (round 12 D3, monogram) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.9 KB | EzBizi iOS app icon (round 12 D3, monogram) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 886 B | EzBizi iOS app icon (round 12 D3, monogram) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.8 KB | EzBizi iOS app icon (round 12 D3, monogram) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 2.8 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.3 KB | EzBizi iOS app icon (round 12 D3, monogram) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 2.8 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 3.8 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 3.8 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 6.1 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 2.5 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 5.0 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 5.6 KB | EzBizi iOS app icon (round 12 D3) |
| apps/ezbizi/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/ezbizi/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 4.6 KB | EzBizi iOS launch image (round 12 D3) |
| apps/ezbizi/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 9.9 KB | EzBizi iOS launch image (round 12 D3) |
| apps/ezbizi/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 17.2 KB | EzBizi iOS launch image (round 12 D3) |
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
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 133.7 KB | EzBizi macOS app icon (round 12 D3, Apple template) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 6.0 KB | EzBizi macOS app icon (round 12 D3, Apple template) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 611 B | EzBizi macOS app icon (round 12 D3, Apple template) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 11.1 KB | EzBizi macOS app icon (round 12 D3, Apple template) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.3 KB | EzBizi macOS app icon (round 12 D3, Apple template) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 27.6 KB | EzBizi macOS app icon (round 12 D3, Apple template) |
| apps/ezbizi/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 2.6 KB | EzBizi macOS app icon (round 12 D3, Apple template) |
| apps/ezbizi/macos/AppIcon.icns | icns 16-1024 | 225.4 KB | EzBizi macOS .icns (round 12) |
| apps/ezbizi/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 111.0 KB | EzBizi Windows app icon (round 12 D3; B2 monogram to 64) |

### EzChat app icons

| File | Pixels | Bytes | Use |
|---|---|---|---|
| apps/ezchat/android/play-icon-512.png | 512x512 (no alpha) | 30.0 KB | EzChat Google Play icon (round 12 D3) |
| apps/ezchat/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 335 B | Adaptive icon definition |
| apps/ezchat/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 3.0 KB | EzChat Android launcher (round 12 D3) |
| apps/ezchat/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.1 KB | EzChat adaptive background |
| apps/ezchat/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 2.8 KB | EzChat adaptive foreground (round 12 D3, safe zone) |
| apps/ezchat/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.2 KB | EzChat themed-icon monochrome (letters) |
| apps/ezchat/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.5 KB | EzChat Android launcher (round 12 D3, monogram) |
| apps/ezchat/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.4 KB | EzChat adaptive background |
| apps/ezchat/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 1.9 KB | EzChat adaptive foreground (round 12 D3, safe zone) |
| apps/ezchat/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 857 B | EzChat themed-icon monochrome (letters) |
| apps/ezchat/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 3.9 KB | EzChat Android launcher (round 12 D3) |
| apps/ezchat/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.1 KB | EzChat adaptive background |
| apps/ezchat/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 3.8 KB | EzChat adaptive foreground (round 12 D3, safe zone) |
| apps/ezchat/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 1.6 KB | EzChat themed-icon monochrome (letters) |
| apps/ezchat/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 6.1 KB | EzChat Android launcher (round 12 D3) |
| apps/ezchat/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 5.0 KB | EzChat adaptive background |
| apps/ezchat/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 5.8 KB | EzChat adaptive foreground (round 12 D3, safe zone) |
| apps/ezchat/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 2.5 KB | EzChat themed-icon monochrome (letters) |
| apps/ezchat/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 8.7 KB | EzChat Android launcher (round 12 D3) |
| apps/ezchat/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 7.4 KB | EzChat adaptive background |
| apps/ezchat/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 8.2 KB | EzChat adaptive foreground (round 12 D3, safe zone) |
| apps/ezchat/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 3.6 KB | EzChat themed-icon monochrome (letters) |
| apps/ezchat/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezchat/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 76.1 KB | EzChat iOS 18 default (round 12 D3) |
| apps/ezchat/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 32.7 KB | EzChat iOS 18 dark (transparent) |
| apps/ezchat/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 31.0 KB | EzChat iOS 18 tinted (grayscale) |
| apps/ezchat/ios/AppIcon-ios18.appiconset/Contents.json |  | 714 B | Xcode 16+ single-size icon set with dark + tinted |
| apps/ezchat/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 76.1 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 663 B | EzChat iOS app icon (round 12 D3, monogram) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.2 KB | EzChat iOS app icon (round 12 D3, monogram) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.8 KB | EzChat iOS app icon (round 12 D3, monogram) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 888 B | EzChat iOS app icon (round 12 D3, monogram) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.6 KB | EzChat iOS app icon (round 12 D3, monogram) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 3.7 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.2 KB | EzChat iOS app icon (round 12 D3, monogram) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 3.4 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 4.9 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 4.9 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 8.2 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 3.1 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 6.6 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 7.4 KB | EzChat iOS app icon (round 12 D3) |
| apps/ezchat/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/ezchat/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 5.6 KB | EzChat iOS launch image (round 12 D3) |
| apps/ezchat/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 13.0 KB | EzChat iOS launch image (round 12 D3) |
| apps/ezchat/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 21.2 KB | EzChat iOS launch image (round 12 D3) |
| apps/ezchat/light/android/play-icon-512.png | 512x512 (no alpha) | 38.9 KB | EzChat Google Play store icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 267 B | Adaptive icon definition |
| apps/ezchat/light/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 1.7 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 318 B | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 4.6 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.0 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 212 B | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 2.7 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 2.5 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 462 B | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 7.2 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 3.8 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 755 B | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 13.1 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 9.7 KB | EzChat Android legacy launcher icon (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 1.1 KB | EzChat Android adaptive background (light mode, white background) |
| apps/ezchat/light/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 19.8 KB | EzChat Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezchat/light/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezchat/light/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 103.8 KB | EzChat iOS app icon (light mode, white background), App Store marketing, no alpha |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 368 B | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 834 B | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.3 KB | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 609 B | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.3 KB | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 2.2 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 834 B | EzChat iOS app icon (light mode, white background) (glyph only) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 2.1 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 3.1 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 3.1 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 8.6 KB | EzChat iOS app icon (light mode, white background) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 1.9 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 4.0 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 4.4 KB | EzChat iOS app icon (light mode, white background) (glyph + name) |
| apps/ezchat/light/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 114.8 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 4.5 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 425 B | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 15.8 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 819 B | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 39.7 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 1.8 KB | EzChat macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezchat/light/macos/AppIcon.icns | icns 16-1024 | 235.8 KB | EzChat macOS .icns (light mode, white background) (16-1024) |
| apps/ezchat/light/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 116.5 KB | EzChat Windows app icon (light mode, white background) (16-256; glyph only to 64, glyph + name at 128, full at 256) |
| apps/ezchat/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 124.4 KB | EzChat macOS app icon (round 12 D3, Apple template) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 6.9 KB | EzChat macOS app icon (round 12 D3, Apple template) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 569 B | EzChat macOS app icon (round 12 D3, Apple template) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 13.6 KB | EzChat macOS app icon (round 12 D3, Apple template) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.2 KB | EzChat macOS app icon (round 12 D3, Apple template) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 31.1 KB | EzChat macOS app icon (round 12 D3, Apple template) |
| apps/ezchat/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 2.4 KB | EzChat macOS app icon (round 12 D3, Apple template) |
| apps/ezchat/macos/AppIcon.icns | icns 16-1024 | 228.6 KB | EzChat macOS .icns (round 12) |
| apps/ezchat/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 114.0 KB | EzChat Windows app icon (round 12 D3; B2 monogram to 64) |

### EzTech app icons

| File | Pixels | Bytes | Use |
|---|---|---|---|
| apps/eztech/android/play-icon-512.png | 512x512 (no alpha) | 30.3 KB | EzTech Google Play icon (round 12 D3) |
| apps/eztech/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 335 B | Adaptive icon definition |
| apps/eztech/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 3.1 KB | EzTech Android launcher (round 12 D3) |
| apps/eztech/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.1 KB | EzTech adaptive background |
| apps/eztech/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 2.7 KB | EzTech adaptive foreground (round 12 D3, safe zone) |
| apps/eztech/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.2 KB | EzTech themed-icon monochrome (letters) |
| apps/eztech/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.4 KB | EzTech Android launcher (round 12 D3, monogram) |
| apps/eztech/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.4 KB | EzTech adaptive background |
| apps/eztech/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 1.7 KB | EzTech adaptive foreground (round 12 D3, safe zone) |
| apps/eztech/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 831 B | EzTech themed-icon monochrome (letters) |
| apps/eztech/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 4.1 KB | EzTech Android launcher (round 12 D3) |
| apps/eztech/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.1 KB | EzTech adaptive background |
| apps/eztech/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 3.5 KB | EzTech adaptive foreground (round 12 D3, safe zone) |
| apps/eztech/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 1.6 KB | EzTech themed-icon monochrome (letters) |
| apps/eztech/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 6.4 KB | EzTech Android launcher (round 12 D3) |
| apps/eztech/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 4.9 KB | EzTech adaptive background |
| apps/eztech/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 5.7 KB | EzTech adaptive foreground (round 12 D3, safe zone) |
| apps/eztech/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 2.5 KB | EzTech themed-icon monochrome (letters) |
| apps/eztech/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 8.9 KB | EzTech Android launcher (round 12 D3) |
| apps/eztech/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 7.3 KB | EzTech adaptive background |
| apps/eztech/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 7.8 KB | EzTech adaptive foreground (round 12 D3, safe zone) |
| apps/eztech/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 3.5 KB | EzTech themed-icon monochrome (letters) |
| apps/eztech/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/eztech/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 78.3 KB | EzTech iOS 18 default (round 12 D3) |
| apps/eztech/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 31.2 KB | EzTech iOS 18 dark (transparent) |
| apps/eztech/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 30.9 KB | EzTech iOS 18 tinted (grayscale) |
| apps/eztech/ios/AppIcon-ios18.appiconset/Contents.json |  | 714 B | Xcode 16+ single-size icon set with dark + tinted |
| apps/eztech/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 78.3 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 651 B | EzTech iOS app icon (round 12 D3, monogram) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.2 KB | EzTech iOS app icon (round 12 D3, monogram) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.8 KB | EzTech iOS app icon (round 12 D3, monogram) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 886 B | EzTech iOS app icon (round 12 D3, monogram) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.7 KB | EzTech iOS app icon (round 12 D3, monogram) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 3.8 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.2 KB | EzTech iOS app icon (round 12 D3, monogram) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 3.5 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 5.1 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 5.1 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 8.5 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 3.2 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 6.9 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 7.6 KB | EzTech iOS app icon (round 12 D3) |
| apps/eztech/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/eztech/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 5.8 KB | EzTech iOS launch image (round 12 D3) |
| apps/eztech/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 13.1 KB | EzTech iOS launch image (round 12 D3) |
| apps/eztech/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 21.6 KB | EzTech iOS launch image (round 12 D3) |
| apps/eztech/light/android/play-icon-512.png | 512x512 (no alpha) | 25.0 KB | EzTech Google Play store icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 267 B | Adaptive icon definition |
| apps/eztech/light/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 1.6 KB | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 318 B | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 4.0 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 921 B | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 212 B | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 2.5 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 2.3 KB | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 462 B | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 5.3 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 3.3 KB | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 755 B | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 9.4 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 7.2 KB | EzTech Android legacy launcher icon (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 1.1 KB | EzTech Android adaptive background (light mode, white background) |
| apps/eztech/light/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 13.8 KB | EzTech Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/eztech/light/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/eztech/light/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 62.6 KB | EzTech iOS app icon (light mode, white background), App Store marketing, no alpha |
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
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 6.6 KB | EzTech iOS app icon (light mode, white background) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 1.7 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 3.4 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 3.8 KB | EzTech iOS app icon (light mode, white background) (glyph + name) |
| apps/eztech/light/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 91.6 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 4.3 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 382 B | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 12.5 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 804 B | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 29.5 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 1.6 KB | EzTech macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/eztech/light/macos/AppIcon.icns | icns 16-1024 | 185.0 KB | EzTech macOS .icns (light mode, white background) (16-1024) |
| apps/eztech/light/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 112.1 KB | EzTech Windows app icon (light mode, white background) (16-256; glyph only to 64, glyph + name at 128, full at 256) |
| apps/eztech/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 130.7 KB | EzTech macOS app icon (round 12 D3, Apple template) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 7.0 KB | EzTech macOS app icon (round 12 D3, Apple template) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 575 B | EzTech macOS app icon (round 12 D3, Apple template) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 13.7 KB | EzTech macOS app icon (round 12 D3, Apple template) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.1 KB | EzTech macOS app icon (round 12 D3, Apple template) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 31.7 KB | EzTech macOS app icon (round 12 D3, Apple template) |
| apps/eztech/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 2.4 KB | EzTech macOS app icon (round 12 D3, Apple template) |
| apps/eztech/macos/AppIcon.icns | icns 16-1024 | 236.3 KB | EzTech macOS .icns (round 12) |
| apps/eztech/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 114.1 KB | EzTech Windows app icon (round 12 D3; B2 monogram to 64) |

### EzCall app icons

| File | Pixels | Bytes | Use |
|---|---|---|---|
| apps/ezcall/android/play-icon-512.png | 512x512 (no alpha) | 28.5 KB | EzCall Google Play icon (round 12 D3) |
| apps/ezcall/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 335 B | Adaptive icon definition |
| apps/ezcall/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 2.9 KB | EzCall Android launcher (round 12 D3) |
| apps/ezcall/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.2 KB | EzCall adaptive background |
| apps/ezcall/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 2.5 KB | EzCall adaptive foreground (round 12 D3, safe zone) |
| apps/ezcall/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.1 KB | EzCall themed-icon monochrome (letters) |
| apps/ezcall/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.4 KB | EzCall Android launcher (round 12 D3, monogram) |
| apps/ezcall/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.5 KB | EzCall adaptive background |
| apps/ezcall/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 1.6 KB | EzCall adaptive foreground (round 12 D3, safe zone) |
| apps/ezcall/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 813 B | EzCall themed-icon monochrome (letters) |
| apps/ezcall/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 3.7 KB | EzCall Android launcher (round 12 D3) |
| apps/ezcall/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.2 KB | EzCall adaptive background |
| apps/ezcall/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 3.4 KB | EzCall adaptive foreground (round 12 D3, safe zone) |
| apps/ezcall/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 1.5 KB | EzCall themed-icon monochrome (letters) |
| apps/ezcall/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 5.8 KB | EzCall Android launcher (round 12 D3) |
| apps/ezcall/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 5.1 KB | EzCall adaptive background |
| apps/ezcall/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 5.4 KB | EzCall adaptive foreground (round 12 D3, safe zone) |
| apps/ezcall/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 2.3 KB | EzCall themed-icon monochrome (letters) |
| apps/ezcall/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 8.1 KB | EzCall Android launcher (round 12 D3) |
| apps/ezcall/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 7.5 KB | EzCall adaptive background |
| apps/ezcall/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 7.6 KB | EzCall adaptive foreground (round 12 D3, safe zone) |
| apps/ezcall/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 3.4 KB | EzCall themed-icon monochrome (letters) |
| apps/ezcall/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezcall/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 74.8 KB | EzCall iOS 18 default (round 12 D3) |
| apps/ezcall/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 29.8 KB | EzCall iOS 18 dark (transparent) |
| apps/ezcall/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 28.8 KB | EzCall iOS 18 tinted (grayscale) |
| apps/ezcall/ios/AppIcon-ios18.appiconset/Contents.json |  | 714 B | Xcode 16+ single-size icon set with dark + tinted |
| apps/ezcall/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 74.8 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 641 B | EzCall iOS app icon (round 12 D3, monogram) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.2 KB | EzCall iOS app icon (round 12 D3, monogram) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.7 KB | EzCall iOS app icon (round 12 D3, monogram) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 914 B | EzCall iOS app icon (round 12 D3, monogram) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.6 KB | EzCall iOS app icon (round 12 D3, monogram) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 3.5 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.2 KB | EzCall iOS app icon (round 12 D3, monogram) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 3.2 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 4.6 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 4.6 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 7.5 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 2.9 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 6.3 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 7.1 KB | EzCall iOS app icon (round 12 D3) |
| apps/ezcall/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/ezcall/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 5.4 KB | EzCall iOS launch image (round 12 D3) |
| apps/ezcall/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 12.2 KB | EzCall iOS launch image (round 12 D3) |
| apps/ezcall/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 20.1 KB | EzCall iOS launch image (round 12 D3) |
| apps/ezcall/light/android/play-icon-512.png | 512x512 (no alpha) | 18.4 KB | EzCall Google Play store icon (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 267 B | Adaptive icon definition |
| apps/ezcall/light/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 1.5 KB | EzCall Android legacy launcher icon (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 318 B | EzCall Android adaptive background (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 3.3 KB | EzCall Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezcall/light/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 766 B | EzCall Android legacy launcher icon (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 212 B | EzCall Android adaptive background (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 2.2 KB | EzCall Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezcall/light/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 2.0 KB | EzCall Android legacy launcher icon (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 462 B | EzCall Android adaptive background (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 4.7 KB | EzCall Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezcall/light/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 3.1 KB | EzCall Android legacy launcher icon (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 755 B | EzCall Android adaptive background (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 7.6 KB | EzCall Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezcall/light/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 5.9 KB | EzCall Android legacy launcher icon (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 1.1 KB | EzCall Android adaptive background (light mode, white background) |
| apps/ezcall/light/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 10.9 KB | EzCall Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezcall/light/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezcall/light/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 45.1 KB | EzCall iOS app icon (light mode, white background), App Store marketing, no alpha |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 265 B | EzCall iOS app icon (light mode, white background) (glyph only) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 593 B | EzCall iOS app icon (light mode, white background) (glyph only) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 975 B | EzCall iOS app icon (light mode, white background) (glyph only) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 424 B | EzCall iOS app icon (light mode, white background) (glyph only) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 978 B | EzCall iOS app icon (light mode, white background) (glyph only) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 1.8 KB | EzCall iOS app icon (light mode, white background) (glyph + name) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 593 B | EzCall iOS app icon (light mode, white background) (glyph only) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 1.7 KB | EzCall iOS app icon (light mode, white background) (glyph + name) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 2.6 KB | EzCall iOS app icon (light mode, white background) (glyph + name) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 2.6 KB | EzCall iOS app icon (light mode, white background) (glyph + name) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 5.5 KB | EzCall iOS app icon (light mode, white background) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 1.6 KB | EzCall iOS app icon (light mode, white background) (glyph + name) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 3.3 KB | EzCall iOS app icon (light mode, white background) (glyph + name) |
| apps/ezcall/light/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 3.7 KB | EzCall iOS app icon (light mode, white background) (glyph + name) |
| apps/ezcall/light/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezcall/light/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 71.5 KB | EzCall macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezcall/light/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 4.1 KB | EzCall macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezcall/light/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 344 B | EzCall macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezcall/light/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 11.0 KB | EzCall macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezcall/light/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 684 B | EzCall macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezcall/light/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 24.6 KB | EzCall macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezcall/light/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 1.5 KB | EzCall macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezcall/light/macos/AppIcon.icns | icns 16-1024 | 151.5 KB | EzCall macOS .icns (light mode, white background) (16-1024) |
| apps/ezcall/light/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 109.8 KB | EzCall Windows app icon (light mode, white background) (16-256; glyph only to 64, glyph + name at 128, full at 256) |
| apps/ezcall/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezcall/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 131.7 KB | EzCall macOS app icon (round 12 D3, Apple template) |
| apps/ezcall/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 6.6 KB | EzCall macOS app icon (round 12 D3, Apple template) |
| apps/ezcall/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 574 B | EzCall macOS app icon (round 12 D3, Apple template) |
| apps/ezcall/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 13.1 KB | EzCall macOS app icon (round 12 D3, Apple template) |
| apps/ezcall/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.2 KB | EzCall macOS app icon (round 12 D3, Apple template) |
| apps/ezcall/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 30.3 KB | EzCall macOS app icon (round 12 D3, Apple template) |
| apps/ezcall/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 2.4 KB | EzCall macOS app icon (round 12 D3, Apple template) |
| apps/ezcall/macos/AppIcon.icns | icns 16-1024 | 233.0 KB | EzCall macOS .icns (round 12) |
| apps/ezcall/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 113.2 KB | EzCall Windows app icon (round 12 D3; B2 monogram to 64) |

### EzPay icons (payments; Settings tab)

| File | Pixels | Bytes | Use |
|---|---|---|---|
| apps/ezpay/android/play-icon-512.png | 512x512 (no alpha) | 34.0 KB | EzPay Play icon (D3) |
| apps/ezpay/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 335 B | Adaptive icon definition |
| apps/ezpay/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 3.3 KB | EzPay Android launcher (round 12 D3) |
| apps/ezpay/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.2 KB | EzPay adaptive background |
| apps/ezpay/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 3.3 KB | EzPay adaptive foreground (round 12 D3, safe zone) |
| apps/ezpay/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.1 KB | EzPay themed-icon monochrome (letters) |
| apps/ezpay/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.6 KB | EzPay Android launcher (round 12 D3, monogram) |
| apps/ezpay/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.5 KB | EzPay adaptive background |
| apps/ezpay/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 2.2 KB | EzPay adaptive foreground (round 12 D3, safe zone) |
| apps/ezpay/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 802 B | EzPay themed-icon monochrome (letters) |
| apps/ezpay/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 4.5 KB | EzPay Android launcher (round 12 D3) |
| apps/ezpay/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.2 KB | EzPay adaptive background |
| apps/ezpay/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 4.6 KB | EzPay adaptive foreground (round 12 D3, safe zone) |
| apps/ezpay/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 1.5 KB | EzPay themed-icon monochrome (letters) |
| apps/ezpay/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 7.1 KB | EzPay Android launcher (round 12 D3) |
| apps/ezpay/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 5.0 KB | EzPay adaptive background |
| apps/ezpay/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 7.2 KB | EzPay adaptive foreground (round 12 D3, safe zone) |
| apps/ezpay/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 2.4 KB | EzPay themed-icon monochrome (letters) |
| apps/ezpay/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 9.8 KB | EzPay Android launcher (round 12 D3) |
| apps/ezpay/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 7.6 KB | EzPay adaptive background |
| apps/ezpay/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 10.0 KB | EzPay adaptive foreground (round 12 D3, safe zone) |
| apps/ezpay/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 3.3 KB | EzPay themed-icon monochrome (letters) |
| apps/ezpay/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezpay/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 86.8 KB | EzPay iOS 18 default (D3) |
| apps/ezpay/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 39.2 KB | EzPay iOS 18 dark |
| apps/ezpay/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 37.6 KB | EzPay iOS 18 tinted |
| apps/ezpay/ios/AppIcon-ios18.appiconset/Contents.json |  | 714 B | Xcode 16+ icon set |
| apps/ezpay/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 86.8 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 657 B | EzPay iOS app icon (round 12 D3, monogram) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.3 KB | EzPay iOS app icon (round 12 D3, monogram) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.9 KB | EzPay iOS app icon (round 12 D3, monogram) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 917 B | EzPay iOS app icon (round 12 D3, monogram) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.8 KB | EzPay iOS app icon (round 12 D3, monogram) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 4.0 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.3 KB | EzPay iOS app icon (round 12 D3, monogram) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 3.8 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 5.8 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 5.8 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 9.1 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 3.5 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 7.5 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 8.2 KB | EzPay iOS app icon (round 12 D3) |
| apps/ezpay/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/ezpay/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 6.5 KB | EzPay iOS launch image (round 12 D3) |
| apps/ezpay/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 14.7 KB | EzPay iOS launch image (round 12 D3) |
| apps/ezpay/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 23.6 KB | EzPay iOS launch image (round 12 D3) |
| apps/ezpay/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest |
| apps/ezpay/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 135.1 KB | EzPay macOS app icon (round 12 D3, Apple template) |
| apps/ezpay/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 7.7 KB | EzPay macOS app icon (round 12 D3, Apple template) |
| apps/ezpay/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 578 B | EzPay macOS app icon (round 12 D3, Apple template) |
| apps/ezpay/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 15.1 KB | EzPay macOS app icon (round 12 D3, Apple template) |
| apps/ezpay/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.2 KB | EzPay macOS app icon (round 12 D3, Apple template) |
| apps/ezpay/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 34.8 KB | EzPay macOS app icon (round 12 D3, Apple template) |
| apps/ezpay/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 2.5 KB | EzPay macOS app icon (round 12 D3, Apple template) |
| apps/ezpay/macos/AppIcon.icns | icns 16-1024 | 250.7 KB | EzPay macOS .icns |
| apps/ezpay/web/apple-touch-icon.png | 180x180 (no alpha) | 6.7 KB | EzPay apple-touch-icon 180 (B2) |
| apps/ezpay/web/favicon.ico | ico 16/32/48 | 14.7 KB | EzPay favicon (B2 monogram) |
| apps/ezpay/web/favicon.png | 64x64 | 2.4 KB | EzPay favicon 64 (B2 monogram) |
| apps/ezpay/web/icons/Icon-192.png | 192x192 | 8.5 KB | EzPay PWA icon 192 (round 12 B2) |
| apps/ezpay/web/icons/Icon-512.png | 512x512 | 31.9 KB | EzPay PWA icon 512 (round 12 B2) |
| apps/ezpay/web/icons/Icon-maskable-192.png | 192x192 (no alpha) | 6.3 KB | EzPay PWA maskable 192 (B2, inside the safe circle) |
| apps/ezpay/web/icons/Icon-maskable-512.png | 512x512 (no alpha) | 23.7 KB | EzPay PWA maskable 512 (B2, inside the safe circle) |
| apps/ezpay/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 115.8 KB | EzPay Windows app icon (round 12 D3; B2 monogram to 64) |

### EzClient icons (customer web app; native sets kept for a future store app)

| File | Pixels | Bytes | Use |
|---|---|---|---|
| apps/ezclient/android/play-icon-512.png | 512x512 (no alpha) | 29.9 KB | EzClient Google Play icon (round 12 D3) |
| apps/ezclient/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 335 B | Adaptive icon definition |
| apps/ezclient/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 3.2 KB | EzClient Android launcher (round 12 D3) |
| apps/ezclient/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 2.1 KB | EzClient adaptive background |
| apps/ezclient/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 2.8 KB | EzClient adaptive foreground (round 12 D3, safe zone) |
| apps/ezclient/android/res/mipmap-hdpi/ic_launcher_monochrome.png | 162x162 | 1.3 KB | EzClient themed-icon monochrome (letters) |
| apps/ezclient/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.4 KB | EzClient Android launcher (round 12 D3, monogram) |
| apps/ezclient/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 1.4 KB | EzClient adaptive background |
| apps/ezclient/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 1.8 KB | EzClient adaptive foreground (round 12 D3, safe zone) |
| apps/ezclient/android/res/mipmap-mdpi/ic_launcher_monochrome.png | 108x108 | 879 B | EzClient themed-icon monochrome (letters) |
| apps/ezclient/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 4.2 KB | EzClient Android launcher (round 12 D3) |
| apps/ezclient/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 3.1 KB | EzClient adaptive background |
| apps/ezclient/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 3.7 KB | EzClient adaptive foreground (round 12 D3, safe zone) |
| apps/ezclient/android/res/mipmap-xhdpi/ic_launcher_monochrome.png | 216x216 | 1.8 KB | EzClient themed-icon monochrome (letters) |
| apps/ezclient/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 6.7 KB | EzClient Android launcher (round 12 D3) |
| apps/ezclient/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 4.9 KB | EzClient adaptive background |
| apps/ezclient/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 5.5 KB | EzClient adaptive foreground (round 12 D3, safe zone) |
| apps/ezclient/android/res/mipmap-xxhdpi/ic_launcher_monochrome.png | 324x324 | 2.7 KB | EzClient themed-icon monochrome (letters) |
| apps/ezclient/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 8.8 KB | EzClient Android launcher (round 12 D3) |
| apps/ezclient/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 7.3 KB | EzClient adaptive background |
| apps/ezclient/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 8.1 KB | EzClient adaptive foreground (round 12 D3, safe zone) |
| apps/ezclient/android/res/mipmap-xxxhdpi/ic_launcher_monochrome.png | 432x432 | 3.8 KB | EzClient themed-icon monochrome (letters) |
| apps/ezclient/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezclient/ios/AppIcon-ios18.appiconset/AppIcon-1024.png | 1024x1024 (no alpha) | 78.4 KB | EzClient iOS 18 default (round 12 D3) |
| apps/ezclient/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png | 1024x1024 | 31.3 KB | EzClient iOS 18 dark (transparent) |
| apps/ezclient/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png | 1024x1024 | 31.6 KB | EzClient iOS 18 tinted (grayscale) |
| apps/ezclient/ios/AppIcon-ios18.appiconset/Contents.json |  | 714 B | Xcode 16+ single-size icon set with dark + tinted |
| apps/ezclient/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 78.4 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 669 B | EzClient iOS app icon (round 12 D3, monogram) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 1.2 KB | EzClient iOS app icon (round 12 D3, monogram) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.7 KB | EzClient iOS app icon (round 12 D3, monogram) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 837 B | EzClient iOS app icon (round 12 D3, monogram) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.6 KB | EzClient iOS app icon (round 12 D3, monogram) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 3.8 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 1.2 KB | EzClient iOS app icon (round 12 D3, monogram) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 3.5 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 5.4 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 5.4 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 8.5 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 3.3 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 7.0 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 7.5 KB | EzClient iOS app icon (round 12 D3) |
| apps/ezclient/ios/LaunchImage.imageset/Contents.json |  | 414 B | Xcode image set manifest |
| apps/ezclient/ios/LaunchImage.imageset/LaunchImage.png | 120x120 | 6.1 KB | EzClient iOS launch image (round 12 D3) |
| apps/ezclient/ios/LaunchImage.imageset/LaunchImage@2x.png | 240x240 | 13.2 KB | EzClient iOS launch image (round 12 D3) |
| apps/ezclient/ios/LaunchImage.imageset/LaunchImage@3x.png | 360x360 | 21.7 KB | EzClient iOS launch image (round 12 D3) |
| apps/ezclient/light/android/play-icon-512.png | 512x512 (no alpha) | 28.5 KB | EzClient Google Play store icon (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-anydpi-v26/ic_launcher.xml |  | 267 B | Adaptive icon definition |
| apps/ezclient/light/android/res/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 1.6 KB | EzClient Android legacy launcher icon (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-hdpi/ic_launcher_background.png | 162x162 (no alpha) | 318 B | EzClient Android adaptive background (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-hdpi/ic_launcher_foreground.png | 162x162 | 3.8 KB | EzClient Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezclient/light/android/res/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 742 B | EzClient Android legacy launcher icon (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-mdpi/ic_launcher_background.png | 108x108 (no alpha) | 212 B | EzClient Android adaptive background (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-mdpi/ic_launcher_foreground.png | 108x108 | 2.3 KB | EzClient Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezclient/light/android/res/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 2.2 KB | EzClient Android legacy launcher icon (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-xhdpi/ic_launcher_background.png | 216x216 (no alpha) | 462 B | EzClient Android adaptive background (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-xhdpi/ic_launcher_foreground.png | 216x216 | 5.2 KB | EzClient Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezclient/light/android/res/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 3.4 KB | EzClient Android legacy launcher icon (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-xxhdpi/ic_launcher_background.png | 324x324 (no alpha) | 755 B | EzClient Android adaptive background (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-xxhdpi/ic_launcher_foreground.png | 324x324 | 10.1 KB | EzClient Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezclient/light/android/res/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 7.2 KB | EzClient Android legacy launcher icon (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-xxxhdpi/ic_launcher_background.png | 432x432 (no alpha) | 1.1 KB | EzClient Android adaptive background (light mode, white background) |
| apps/ezclient/light/android/res/mipmap-xxxhdpi/ic_launcher_foreground.png | 432x432 | 14.6 KB | EzClient Android adaptive foreground (light mode, white background) (108dp, inside the 66% safe zone) |
| apps/ezclient/light/android/res/values/ic_launcher_background.xml |  | 121 B | Fallback flat background colour |
| apps/ezclient/light/ios/AppIcon.appiconset/Contents.json |  | 2.6 KB | Xcode icon set manifest (same names as client/ios/Runner) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-1024x1024@1x.png | 1024x1024 (no alpha) | 79.1 KB | EzClient iOS app icon (light mode, white background), App Store marketing, no alpha |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-20x20@1x.png | 20x20 (no alpha) | 338 B | EzClient iOS app icon (light mode, white background) (glyph only) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-20x20@2x.png | 40x40 (no alpha) | 689 B | EzClient iOS app icon (light mode, white background) (glyph only) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-20x20@3x.png | 60x60 (no alpha) | 1.1 KB | EzClient iOS app icon (light mode, white background) (glyph only) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-29x29@1x.png | 29x29 (no alpha) | 475 B | EzClient iOS app icon (light mode, white background) (glyph only) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-29x29@2x.png | 58x58 (no alpha) | 1.1 KB | EzClient iOS app icon (light mode, white background) (glyph only) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-29x29@3x.png | 87x87 (no alpha) | 1.9 KB | EzClient iOS app icon (light mode, white background) (glyph + name) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-40x40@1x.png | 40x40 (no alpha) | 689 B | EzClient iOS app icon (light mode, white background) (glyph only) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-40x40@2x.png | 80x80 (no alpha) | 1.7 KB | EzClient iOS app icon (light mode, white background) (glyph + name) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-40x40@3x.png | 120x120 (no alpha) | 2.7 KB | EzClient iOS app icon (light mode, white background) (glyph + name) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-60x60@2x.png | 120x120 (no alpha) | 2.7 KB | EzClient iOS app icon (light mode, white background) (glyph + name) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-60x60@3x.png | 180x180 (no alpha) | 6.9 KB | EzClient iOS app icon (light mode, white background) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-76x76@1x.png | 76x76 (no alpha) | 1.6 KB | EzClient iOS app icon (light mode, white background) (glyph + name) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-76x76@2x.png | 152x152 (no alpha) | 3.6 KB | EzClient iOS app icon (light mode, white background) (glyph + name) |
| apps/ezclient/light/ios/AppIcon.appiconset/Icon-App-83.5x83.5@2x.png | 167x167 (no alpha) | 3.8 KB | EzClient iOS app icon (light mode, white background) (glyph + name) |
| apps/ezclient/light/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezclient/light/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 101.7 KB | EzClient macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezclient/light/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 4.2 KB | EzClient macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezclient/light/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 374 B | EzClient macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezclient/light/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 12.8 KB | EzClient macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezclient/light/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 722 B | EzClient macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezclient/light/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 32.6 KB | EzClient macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezclient/light/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 1.6 KB | EzClient macOS app icon (light mode, white background) (Apple template: 824 body, margin, shadow) |
| apps/ezclient/light/macos/AppIcon.icns | icns 16-1024 | 201.8 KB | EzClient macOS .icns (light mode, white background) (16-1024) |
| apps/ezclient/light/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 113.1 KB | EzClient Windows app icon (light mode, white background) (16-256; glyph only to 64, glyph + name at 128, full at 256) |
| apps/ezclient/macos/AppIcon.appiconset/Contents.json |  | 1.3 KB | Xcode icon set manifest (same names as client/macos/Runner) |
| apps/ezclient/macos/AppIcon.appiconset/app_icon_1024.png | 1024x1024 | 128.0 KB | EzClient macOS app icon (round 12 D3, Apple template) |
| apps/ezclient/macos/AppIcon.appiconset/app_icon_128.png | 128x128 | 7.0 KB | EzClient macOS app icon (round 12 D3, Apple template) |
| apps/ezclient/macos/AppIcon.appiconset/app_icon_16.png | 16x16 | 572 B | EzClient macOS app icon (round 12 D3, Apple template) |
| apps/ezclient/macos/AppIcon.appiconset/app_icon_256.png | 256x256 | 13.9 KB | EzClient macOS app icon (round 12 D3, Apple template) |
| apps/ezclient/macos/AppIcon.appiconset/app_icon_32.png | 32x32 | 1.2 KB | EzClient macOS app icon (round 12 D3, Apple template) |
| apps/ezclient/macos/AppIcon.appiconset/app_icon_512.png | 512x512 | 32.0 KB | EzClient macOS app icon (round 12 D3, Apple template) |
| apps/ezclient/macos/AppIcon.appiconset/app_icon_64.png | 64x64 | 2.5 KB | EzClient macOS app icon (round 12 D3, Apple template) |
| apps/ezclient/macos/AppIcon.icns | icns 16-1024 | 234.9 KB | EzClient macOS .icns (round 12) |
| apps/ezclient/web/apple-touch-icon.png | 180x180 (no alpha) | 6.8 KB | EzClient apple-touch-icon 180 (B2) |
| apps/ezclient/web/favicon-32.png | 32x32 | 1.1 KB | EzClient PNG favicon 32 |
| apps/ezclient/web/favicon.ico | ico 16/32/48 | 14.7 KB | EzClient favicon (B2 monogram) |
| apps/ezclient/web/favicon.png | 64x64 | 2.1 KB | EzClient favicon 64 (B2 monogram) |
| apps/ezclient/web/favicon.svg | vector (64x64 units) | 1.4 KB | EzClient scalable SVG favicon (glyph only) |
| apps/ezclient/web/icons/Icon-192.png | 192x192 | 8.4 KB | EzClient PWA icon 192 (round 12 B2) |
| apps/ezclient/web/icons/Icon-512.png | 512x512 | 31.2 KB | EzClient PWA icon 512 (round 12 B2) |
| apps/ezclient/web/icons/Icon-maskable-192.png | 192x192 (no alpha) | 6.3 KB | EzClient PWA maskable 192 (B2, inside the safe circle) |
| apps/ezclient/web/icons/Icon-maskable-512.png | 512x512 (no alpha) | 23.0 KB | EzClient PWA maskable 512 (B2, inside the safe circle) |
| apps/ezclient/windows/app_icon.ico | ico 16/24/32/48/64/128/256 | 114.2 KB | EzClient Windows app icon (round 12 D3; B2 monogram to 64) |

### Drop-ins for client/android (flavoured launcher names)

| File | Pixels | Bytes | Use |
|---|---|---|---|
| client-dropin/android/mipmap-hdpi/ic_launcher.png | 72x72 (no alpha) | 2.5 KB | EzBizi client drop-in (round 12 D3) |
| client-dropin/android/mipmap-hdpi/ic_launcher_ezcall.png | 72x72 (no alpha) | 2.9 KB | EzCall client drop-in (round 12 D3) |
| client-dropin/android/mipmap-hdpi/ic_launcher_ezchat.png | 72x72 (no alpha) | 3.0 KB | EzChat client drop-in (round 12 D3) |
| client-dropin/android/mipmap-hdpi/ic_launcher_eztech.png | 72x72 (no alpha) | 3.1 KB | EzTech client drop-in (round 12 D3) |
| client-dropin/android/mipmap-mdpi/ic_launcher.png | 48x48 (no alpha) | 1.5 KB | EzBizi client drop-in (round 12 D3) |
| client-dropin/android/mipmap-mdpi/ic_launcher_ezcall.png | 48x48 (no alpha) | 1.4 KB | EzCall client drop-in (round 12 D3) |
| client-dropin/android/mipmap-mdpi/ic_launcher_ezchat.png | 48x48 (no alpha) | 1.5 KB | EzChat client drop-in (round 12 D3) |
| client-dropin/android/mipmap-mdpi/ic_launcher_eztech.png | 48x48 (no alpha) | 1.4 KB | EzTech client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xhdpi/ic_launcher.png | 96x96 (no alpha) | 3.2 KB | EzBizi client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xhdpi/ic_launcher_ezcall.png | 96x96 (no alpha) | 3.7 KB | EzCall client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xhdpi/ic_launcher_ezchat.png | 96x96 (no alpha) | 3.9 KB | EzChat client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xhdpi/ic_launcher_eztech.png | 96x96 (no alpha) | 4.1 KB | EzTech client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xxhdpi/ic_launcher.png | 144x144 (no alpha) | 4.6 KB | EzBizi client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xxhdpi/ic_launcher_ezcall.png | 144x144 (no alpha) | 5.8 KB | EzCall client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xxhdpi/ic_launcher_ezchat.png | 144x144 (no alpha) | 6.1 KB | EzChat client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xxhdpi/ic_launcher_eztech.png | 144x144 (no alpha) | 6.4 KB | EzTech client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xxxhdpi/ic_launcher.png | 192x192 (no alpha) | 6.4 KB | EzBizi client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xxxhdpi/ic_launcher_ezcall.png | 192x192 (no alpha) | 8.1 KB | EzCall client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xxxhdpi/ic_launcher_ezchat.png | 192x192 (no alpha) | 8.7 KB | EzChat client drop-in (round 12 D3) |
| client-dropin/android/mipmap-xxxhdpi/ic_launcher_eztech.png | 192x192 (no alpha) | 8.9 KB | EzTech client drop-in (round 12 D3) |

### Web

| File | Pixels | Bytes | Use |
|---|---|---|---|
| web/apple-touch-icon.png | 180x180 (no alpha) | 6.1 KB | apple-touch-icon 180 (B2) |
| web/favicon-32.png | 32x32 | 1.2 KB | PNG favicon 32 (<link rel=icon sizes=32x32>) |
| web/favicon.ico | ico 16/32/48 | 14.7 KB | EzBizi favicon (B2 monogram) |
| web/favicon.png | 64x64 | 2.4 KB | EzBizi favicon 64 (B2 monogram) |
| web/favicon.svg | vector (64x64 units) | 1.8 KB | Scalable SVG favicon |
| web/icons/Icon-192.png | 192x192 | 7.7 KB | EzBizi PWA icon 192 (round 12 B2) |
| web/icons/Icon-512.png | 512x512 | 31.0 KB | EzBizi PWA icon 512 (round 12 B2) |
| web/icons/Icon-maskable-192.png | 192x192 (no alpha) | 5.7 KB | EzBizi PWA maskable 192 (B2, inside the safe circle) |
| web/icons/Icon-maskable-512.png | 512x512 (no alpha) | 22.4 KB | EzBizi PWA maskable 512 (B2, inside the safe circle) |
| web/public/favicon.ico | ico 16/32/48 | 14.7 KB | favicon.ico (B2 monogram) |
| web/safari-pinned-tab.svg | vector (707x549 units) | 1.5 KB | Safari pinned tab / mask-icon (one colour) |

### Integrations and stores

| File | Pixels | Bytes | Use |
|---|---|---|---|
| integrations/email/email-header-600-dark.png | 600x140 (no alpha) | 6.2 KB | Email header logo, dark (600x140) |
| integrations/email/email-header-600-dark@2x.png | 1200x280 (no alpha) | 14.1 KB | Email header logo, dark (1200x280, retina) |
| integrations/email/email-header-600-light.png | 600x140 (no alpha) | 6.1 KB | Email header logo, light (600x140) |
| integrations/email/email-header-600-light@2x.png | 1200x280 (no alpha) | 13.9 KB | Email header logo, light (1200x280, retina) |
| integrations/email/ezclient-email-header-600-dark.png | 600x140 (no alpha) | 3.9 KB | EzClient email header logo, dark (600x140) |
| integrations/email/ezclient-email-header-600-dark@2x.png | 1200x280 (no alpha) | 10.7 KB | EzClient email header logo, dark (1200x280, retina) |
| integrations/email/ezclient-email-header-600-light.png | 600x140 (no alpha) | 5.3 KB | EzClient email header logo, light (600x140) |
| integrations/email/ezclient-email-header-600-light@2x.png | 1200x280 (no alpha) | 14.9 KB | EzClient email header logo, light (1200x280, retina) |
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
| integrations/play-feature-graphic/ezcall-feature-1024x500-dark.png | 1024x500 (no alpha) | 142.8 KB | EzCall Google Play feature graphic (dark) |
| integrations/play-feature-graphic/ezcall-feature-1024x500-light.png | 1024x500 (no alpha) | 20.1 KB | EzCall Google Play feature graphic (light) |
| integrations/play-feature-graphic/ezchat-feature-1024x500-dark.png | 1024x500 (no alpha) | 112.8 KB | EzChat Google Play feature graphic (dark) |
| integrations/play-feature-graphic/ezchat-feature-1024x500-light.png | 1024x500 (no alpha) | 42.3 KB | EzChat Google Play feature graphic (light) |
| integrations/play-feature-graphic/ezclient-feature-1024x500-dark.png | 1024x500 (no alpha) | 134.2 KB | EzClient Google Play feature graphic (dark) |
| integrations/play-feature-graphic/ezclient-feature-1024x500-light.png | 1024x500 (no alpha) | 30.5 KB | EzClient Google Play feature graphic (light) |
| integrations/play-feature-graphic/eztech-feature-1024x500-dark.png | 1024x500 (no alpha) | 134.9 KB | EzTech Google Play feature graphic (dark) |
| integrations/play-feature-graphic/eztech-feature-1024x500-light.png | 1024x500 (no alpha) | 26.8 KB | EzTech Google Play feature graphic (light) |
| integrations/social/ezbizi-avatar-400-dark.png | 400x400 (no alpha) | 14.8 KB | EzBizi social profile avatar 400 (dark; mark inside the circle crop) |
| integrations/social/ezbizi-avatar-400-light.png | 400x400 (no alpha) | 6.7 KB | EzBizi social profile avatar 400 (light; mark inside the circle crop) |
| integrations/social/ezcall-avatar-400-dark.png | 400x400 (no alpha) | 25.3 KB | EzCall social profile avatar 400 (dark; inside the circle crop) |
| integrations/social/ezcall-avatar-400-light.png | 400x400 (no alpha) | 11.9 KB | EzCall social profile avatar 400 (light; inside the circle crop) |
| integrations/social/ezchat-avatar-400-dark.png | 400x400 (no alpha) | 29.8 KB | EzChat social profile avatar 400 (dark; inside the circle crop) |
| integrations/social/ezchat-avatar-400-light.png | 400x400 (no alpha) | 23.6 KB | EzChat social profile avatar 400 (light; inside the circle crop) |
| integrations/social/ezclient-avatar-400-dark.png | 400x400 (no alpha) | 25.8 KB | EzClient social profile avatar 400 (dark; inside the circle crop) |
| integrations/social/ezclient-avatar-400-light.png | 400x400 (no alpha) | 17.2 KB | EzClient social profile avatar 400 (light; inside the circle crop) |
| integrations/social/eztech-avatar-400-dark.png | 400x400 (no alpha) | 27.8 KB | EzTech social profile avatar 400 (dark; inside the circle crop) |
| integrations/social/eztech-avatar-400-light.png | 400x400 (no alpha) | 15.1 KB | EzTech social profile avatar 400 (light; inside the circle crop) |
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
| _build/apps.js |  | 15.8 KB | EzChat/EzTech (and EzCall/EzClient) U1 system: palettes, glyphs, name letters, compositions |
| _build/brand-kit.html |  | 14.6 KB | Brand kit page (added by another session) |
| _build/build.js |  | 22.5 KB | Generator: node _build/build.js g1 g2 g3 g4ezbizi g4ezchat g4eztech g5 g6 g7 g8 (needs node 22+ and Chromium; set CHROME=path) |
| _build/cdp.js |  | 2.5 KB | Headless Chromium renderer over DevTools protocol |
| _build/ezcall-ideas-sheet.png | 2300x1613 (no alpha) | 680.1 KB |  |
| _build/ezclient-ideas-sheet.png | 2300x2362 (no alpha) | 958.7 KB |  |
| _build/ezpay/ezbizi-1024.png | 1024x1024 (no alpha) | 71.1 KB |  |
| _build/ezpay/ezbizi-64.png | 64x64 (no alpha) | 2.0 KB |  |
| _build/ezpay/ezpay-A-64.png | 64x64 (no alpha) | 1.9 KB |  |
| _build/ezpay/ezpay-A-B2-1024.png | 1024x1024 (no alpha) | 68.0 KB |  |
| _build/ezpay/ezpay-A-D3-1024.png | 1024x1024 (no alpha) | 82.4 KB |  |
| _build/ezpay/ezpay-A-wordmark-h-dark.svg | vector | 4.3 KB |  |
| _build/ezpay/ezpay-A-wordmark-h-light.svg | vector | 4.3 KB |  |
| _build/ezpay/ezpay-B-64.png | 64x64 (no alpha) | 2.1 KB |  |
| _build/ezpay/ezpay-B-B2-1024.png | 1024x1024 (no alpha) | 72.2 KB |  |
| _build/ezpay/ezpay-B-D3-1024.png | 1024x1024 (no alpha) | 86.8 KB |  |
| _build/ezpay/ezpay-B-wordmark-h-dark.svg | vector | 4.3 KB |  |
| _build/ezpay/ezpay-B-wordmark-h-light.svg | vector | 4.3 KB |  |
| _build/ezpay/ezpay-sheet.png | 2100x1098 (no alpha) | 291.7 KB |  |
| _build/ezpay/ezpay-tab-24.svg | vector | 1018 B |  |
| _build/ezpay/ezpay.html |  | 12.0 KB |  |
| _build/ezpaylib.js |  | 3.8 KB | EzPay letters (P, y), coin glyph, wordmark and tab icon |
| _build/fullset.js |  | 13.4 KB | Generator for an app full U1 set: node _build/fullset.js ezchat:A eztech:A |
| _build/glyphs.js |  | 5.6 KB | Glyph library: original EzBizi paths + constructed Chat/Tech letters |
| _build/hmarks.js |  | 3.3 KB | Header wordmarks with the app mark top right |
| _build/ideas2.js |  | 17.2 KB | Glyph helpers used by apps.js (bubble, masks, By EzBizi block) |
| _build/ideas3.js |  | 6.8 KB | Layout helpers used by apps.js |
| _build/ideas5.js |  | 7.0 KB | Upright gear and drop-shadow helpers used by apps.js |
| _build/install12.js |  | 10.6 KB | Round 12 installer: client launchers, assets/logo/<app>, brand kit sets |
| _build/installezpay.js |  | 10.5 KB | EzPay installer (round-12 construction, teal) |
| _build/manifest.json |  | 150.5 KB | Per-file use notes (source of this README) |
| _build/mark.js |  | 2.6 KB | Colour schemes, placement, gradient |
| _build/path.js |  | 2.7 KB | SVG path parser/bbox |
| _build/png.js |  | 2.7 KB | PNG decode/encode (no dependencies) |
| _build/r12lib.js |  | 6.4 KB | Round 12 icon composition (D3 app / B2 web / white-mark monogram) |
| _build/tiles12.js |  | 683 B | Switch-app tiles (round-12 64 px icon) |
| _build/webset.js |  | 4.2 KB | Generator for an app web/PWA icons and email header: node _build/webset.js ezclient:A |

### Top level

| File | Pixels | Bytes | Use |
|---|---|---|---|
| overview.png | 1800x1328 (no alpha) | 387.1 KB | Overview contact sheet of the whole kit |
