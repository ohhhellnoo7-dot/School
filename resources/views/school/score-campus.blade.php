<svg viewBox="0 0 600 130" aria-hidden="true" preserveAspectRatio="none">
<defs>
    <linearGradient id="sb-roof" x2="0" y2="1"><stop stop-color="var(--sb-sky)"/><stop offset="1" stop-color="var(--sb-brand)"/></linearGradient>
    <linearGradient id="sb-wall" x2=".15" y2="1"><stop stop-color="var(--sb-sky)"/><stop offset=".35" stop-color="var(--surface)"/><stop offset="1" stop-color="var(--sb-line)"/></linearGradient>
    <linearGradient id="sb-leaves" x2=".35" y2="1"><stop stop-color="#d4e94f"/><stop offset=".5" stop-color="#71bb43"/><stop offset="1" stop-color="#18815c"/></linearGradient>
    <g id="sb-tree">
        <path fill="url(#sb-leaves)" d="M0 0Q-44 4-34-30Q-51-52-25-64Q-21-96 6-84Q27-93 29-68Q53-60 37-41Q58-9 0 0"/>
        <path opacity=".55" fill="#1d8554" d="M-35-28Q-17-18-15-48Q9-31 18-66Q22-42 37-46Q52-5 0 0Q-30 2-35-28"/>
        <path fill="#415a40" d="M-4 17L-1-16L-24-38L0-23L3-56L5-26L25-46L5-19L6 17Z"/>
    </g>
    <pattern id="sb-windows" width="34" height="28" patternUnits="userSpaceOnUse" x="5" y="5">
        <path fill="url(#sb-roof)" d="M5 2h23v17H5z"/>
        <path stroke="var(--surface)" stroke-width="2" d="M12 2v18M21 2v18M5 8h23"/>
        <path stroke="var(--sb-line)" stroke-width="3" d="M1 22h32"/>
    </pattern>
</defs>
<g id="sb-campus">
<path fill="var(--surface)" opacity=".7" d="M14 65q0-23 31-17q20-43 51-17q15-43 55-16q26-6 35 24q31-5 45 26M413 57q14-26 34-19q18-33 44-6q19-14 40 25"/>
<path fill="#72bd94" opacity=".75" d="M0 120q24-56 82-45q38-47 87-18q26-17 64 2h196q35-33 75 5q61-29 96 32v34H0"/>
<path fill="#97d35e" d="M0 119q200-26 600-9v20H0z"/>
<use href="#sb-tree" transform="translate(193 101) scale(.76)"/>
<use href="#sb-tree" transform="translate(491 108) scale(.75)"/>
<path fill="url(#sb-wall)" d="M212 52h255v60H212z"/>
<path fill="url(#sb-windows)" d="M212 58h255v53H212z"/>
<path fill="url(#sb-roof)" d="M191 57l37-19h225l38 19z"/>
<path stroke="var(--surface)" stroke-width="5" d="M213 59v52m252-52v52M205 85h268"/>
<path fill="url(#sb-wall)" d="M290 51l50-31 50 31v63H290z"/>
<path stroke="url(#sb-roof)" stroke-width="6" fill="none" d="M282 54l58-35 58 35"/>
<circle cx="340" cy="40" r="8" fill="var(--surface)" stroke="#dbac64" stroke-width="2"/>
<path stroke="var(--text-primary)" d="M340 34v6l4 2" fill="none"/>
<path fill="url(#sb-windows)" d="M305 57h70v25H305z"/>
<path fill="#244675" d="M312 84h56v28h-56z"/>
<path fill="#89a7cc" d="M325 86h30v26h-30z"/>
<path stroke="var(--surface)" stroke-width="7" d="M296 55v57m88-57v57m-70-30v30m52-30v30M285 82h110M291 55h98"/>
<path fill="var(--sb-line)" d="M293 111h94l14 9H279z"/>
@foreach([[60,112,.58],[116,105,.88],[167,108,.64],[206,106,.39],[544,105,1],[498,109,.51],[582,111,.66],[246,115,.26],[274,114,.23],[423,114,.32],[454,114,.28],[87,117,.35],[145,117,.36],[520,116,.38]] as [$x,$y,$size])
<use href="#sb-tree" transform="translate({{ $x }} {{ $y }}) scale({{ $size }})"/>
@endforeach
</g>
</svg>
