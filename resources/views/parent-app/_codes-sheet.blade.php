{{-- Invite code slips (25 Nov 2026): six a page, two across and three down,
     cut along the dashed lines. Sized to fit A4 and Letter alike — the page
     margin is 10mm and the slips take 188 × 246mm. Used by the codes sheet
     and after the parent flyer ("Include codes on flyer").
     $slips: InvitationController::slips(); $printedOn: "Wed, Nov 25". --}}
<style>
    .slips-page { width: 188mm; margin: 0 auto 24px; background: #fff; color: #1d2140; font-family: Inter, system-ui, sans-serif; }
    .slips-top { display: flex; justify-content: space-between; gap: 12px; font-size: 12px; line-height: 16px; color: #555b74; padding: 0 0 2.5mm; }
    .slips-top b { color: #1d2140; }
    .slips-grid { display: grid; grid-template-columns: 94mm 94mm; grid-auto-rows: 82mm; border-top: 1.5px dashed #8a8fa6; border-left: 1.5px dashed #8a8fa6; }
    .slip { border-right: 1.5px dashed #8a8fa6; border-bottom: 1.5px dashed #8a8fa6; padding: 5mm 5.5mm; display: flex; flex-direction: column; gap: 2mm; overflow: hidden; break-inside: avoid; }
    .slip-head { display: flex; justify-content: space-between; align-items: baseline; font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
    .slip-head .brand { color: #5a63c9; }
    .slip-head .room { color: #555b74; letter-spacing: .04em; }
    .slip h3 { margin: 0; font-size: 19px; line-height: 24px; font-weight: 700; }
    .slip .join { margin: -1mm 0 0; font-size: 13px; line-height: 18px; color: #555b74; }
    .slip .code { font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 30px; line-height: 38px; font-weight: 700; letter-spacing: .1em; text-align: center; border: 1.5px solid #1d2140; border-radius: 10px; padding: 1mm 0; }
    .slip .how { display: flex; gap: 3.5mm; align-items: flex-start; }
    .slip .how img { width: 27mm; height: 27mm; flex: none; }
    .slip ol { margin: 0; padding-left: 16px; font-size: 12px; line-height: 16px; display: grid; gap: 1.2mm; }
    .slip .foot { margin-top: auto; display: flex; justify-content: space-between; gap: 8px; font-size: 12px; line-height: 16px; color: #555b74; }
    .slip .foot b { color: #1d2140; }
    @media print {
        .slips-page { margin: 0; break-after: page; }
        .slips-page:last-child { break-after: auto; }
    }
</style>
@foreach(array_chunk($slips, 6) as $page)
    <section class="slips-page" data-slips-page>
        <div class="slips-top"><b>{{ config('daycare.parent_app.name') }} · Family app invite codes</b><span>Printed {{ $printedOn }} · cut along the dashed lines</span></div>
        <div class="slips-grid">
            @foreach($page as $s)
                <article class="slip" data-slip>
                    <div class="slip-head"><span class="brand">{{ config('daycare.parent_app.name') }}</span><span class="room">{{ $s['room'] }}</span></div>
                    <h3>Hi {{ $s['grownUp'] }}!</h3>
                    <p class="join">Join {{ $s['child'] }}’s family app</p>
                    <div class="code" data-slip-code>{{ $s['code'] }}</div>
                    <div class="how">
                        @if($s['qr'])<img src="{{ $s['qr'] }}" alt="QR code to join">@endif
                        <ol>
                            <li>Scan the QR, or go to <b>{{ $s['base'] }}</b></li>
                            <li>Type the code above</li>
                            <li>Set your username and a password</li>
                        </ol>
                    </div>
                    <div class="foot"><span>Expires <b>{{ $s['expires'] }}</b></span><span>Front desk can make a new one</span></div>
                </article>
            @endforeach
        </div>
    </section>
@endforeach
