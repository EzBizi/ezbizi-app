@props(['url'])
<tr>
<td class="header">
{{--
    The navy band of the sign-in page (UI queue 39, Jose's 1, 2026-10-01: "ezbizi
    colors, etc, not just text").

    The 12-02 wordmark (white "Bizi" and arrow) on its own navy tile, one
    hosted PNG at 2x (mail clients do not draw SVG). The navy is inside the
    image because a dark mode recolours backgrounds and text but not images:
    Gmail on iPhone turned the old text "Bizi" dark on the dark band (Jose
    12-03). The band is the tile's flat navy, so the tile has no seam. Clients
    that block remote images show the alt text, the word itself.

    The colour is set twice, a solid navy and then the gradient, because
    Outlook drops background-image and keeps background-color.
--}}
<table class="band" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="band-cell">
<a href="{{ $url }}" class="wordmark"><img src="{{ rtrim((string) config('ezbizi.hosts.customer'), '/') }}/brand/ezbizi-email-tile-dark@2x.png" width="120" height="44" alt="EzBizi" style="display: block; border: 0; color: #ffffff; font-size: 20px; font-weight: 800;"></a>
</td>
</tr>
</table>
</td>
</tr>
