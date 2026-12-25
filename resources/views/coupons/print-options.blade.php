@if($coupon->delivery_method === \App\Enums\CouponDeliveryMethod::Print)
    <div id="print-options" class="text-start" hidden>
        <div class="d-flex flex-wrap gap-2 align-items-end">
            <label>Card size
                <select class="form-select" id="card-size">
                    <option value="4,3">4 × 3 in · Small</option>
                    <option value="6,4" selected>6 × 4 in · Photo</option>
                    <option value="7,5">7 × 5 in · Greeting card</option>
                    <option data-unit="mm" value="148,105">A6 · 148 × 105 mm</option>
                    <option data-unit="mm" value="210,148">A5 · 210 × 148 mm</option>
                    <option value="">Full page · All details</option>
                </select>
            </label>
            <label>Orientation
                <select class="form-select" id="card-orientation">
                    <option value="landscape">Landscape</option>
                    <option value="portrait">Portrait</option>
                </select>
            </label>
            <button class="btn btn-primary" id="print-card" type="button">Print</button>
        </div>
        <p id="card-note" class="small mt-2" role="status"></p>
    </div>
    <template id="card-template">
        <article id="printed-card">
            <header>
                <strong>{{ $organization->name }}</strong>
                <div>{{ $coupon->discount_type === \App\Enums\CouponDiscountType::Fixed ? 'Gift card balance' : 'Coupon discount' }}</div>
                <b>
                    @if($coupon->discount_type === \App\Enums\CouponDiscountType::Fixed)
                        {{ $money->format($coupon->remaining_amount_minor, $organization->currency) }}
                    @else
                        {{ rtrim(rtrim(number_format($coupon->percentage_bps / 100, 2), '0'), '.') }}% off
                    @endif
                </b>
                @if($coupon->recipient_name)
                    <div>For <strong>{{ $coupon->recipient_name }}</strong></div>
                @endif
                @if($coupon->message)
                    <div>{{ $coupon->message }}</div>
                @endif
            </header>
            <section>
                <strong>{{ $coupon->code }}</strong>
                <div>Scan to redeem</div>
                <div>Password shared separately</div>
            </section>
            <footer>
                <div>{{ $coupon->isExpired() ? 'Expired' : $coupon->status->label() }} · {{ $coupon->expires_on ? 'Expires '.$coupon->expires_on->format('M j, Y') : 'Never expires' }}</div>
                <div>Valid for {{ $coupon->applies_to_all ? 'all appointment types' : ($coupon->appointmentTypes->pluck('name')->join(', ') ?: 'no appointment types') }}</div>
                <div>Cannot be cancelled or refunded at buyer request.</div>
            </footer>
        </article>
    </template>
    @push('head')
        <style>
            #printed-card {
                position: absolute;
                right: 100%;
                visibility: hidden;
                box-sizing: border-box;
                display: grid;
                grid-template-columns: minmax(0, 1fr) 39%;
                align-content: safe center;
                align-items: center;
                gap: .08in;
                padding: .12in;
                border: 1pt solid #243748;
                font: 12pt/1.18 Arial, sans-serif;
                color: #152b40;
                background: white;
                text-align: center;
                overflow-wrap: anywhere;
                break-inside: avoid;
            }
            #printed-card.portrait { grid-template-columns: 100%; }
            #printed-card b { display: block; font-size: 1.8em; }
            #printed-card section { font-size: .9em; }
            #printed-card footer {
                grid-column: 1 / -1;
                border-top: 1px solid;
                padding-top: .05in;
                font-size: .9em;
            }
            #printed-card .coupon-qr, #printed-card svg {
                display: block;
                width: var(--qr);
                height: var(--qr);
                margin: 0 auto .04in !important;
            }
            @media print {
                @page cardLandscape { size: landscape; margin: 0.25in; }
                @page cardPortrait { size: portrait; margin: 0.25in; }
                body.card-printing { page: cardLandscape; }
                body.card-printing:has(#printed-card.portrait) { page: cardPortrait; }
                body.card-printing > :not(#printed-card) { display: none !important; }
                body.card-printing { display: block !important; margin: 0; min-height: 0 !important; }
                body.card-printing #printed-card { position: static; visibility: visible; margin: auto; }
                body:not(.card-printing) #printed-card { display: none; }
                .coupon-sheet { overflow-wrap: anywhere; }
            }
        </style>
    @endpush
    @push('scripts')
        <script>
            (() => {
                const size = document.getElementById('card-size');
                const orientation = document.getElementById('card-orientation');
                const note = document.getElementById('card-note');
                const button = document.getElementById('print-card');
                const card = document.getElementById('card-template').content.firstElementChild.cloneNode(true);
                const qr = document.querySelector('.coupon-sheet .coupon-qr');
                card.querySelector('section').prepend(qr.cloneNode(true));
                document.body.append(card);

                function update() {
                    document.body.classList.remove('card-printing');
                    orientation.disabled = !size.value;
                    button.disabled = false;
                    if (!size.value) {
                        note.textContent = 'Choose paper and orientation in your print dialog.';
                        return;
                    }
                    const portrait = orientation.value === 'portrait';
                    const [long, short] = size.value.split(',').map(Number);
                    const unit = size.selectedOptions[0].dataset.unit || 'in';
                    const [width, height] = portrait ? [short, long] : [long, short];
                    card.classList.toggle('portrait', portrait);
                    card.style.width = width + unit;
                    card.style.height = height + unit;
                    card.style.setProperty('--qr', long === 4 ? '1in' : '1.25in');

                    // Measure the actual message and list of services before printing.
                    for (let points = long === 4 ? 10 : 14; points >= 9; points--) {
                        card.style.fontSize = points + 'pt';
                        if (card.scrollHeight <= card.clientHeight && card.scrollWidth <= card.clientWidth) {
                            document.body.classList.add('card-printing');
                            note.textContent = width + ' × ' + height + ' ' + unit + '. Use Letter or A4 paper in ' + orientation.value + ' at 100% scale, turn off headers and footers, then trim along the border.';
                            return;
                        }
                    }
                    button.disabled = true;
                    note.textContent = 'The details won’t fit. Choose a larger card or Full page to print everything.';
                }

                size.addEventListener('change', update);
                orientation.addEventListener('change', update);
                button.addEventListener('click', () => window.print());
                document.getElementById('print-options').hidden = false;
                update();
            })();
        </script>
    @endpush
    <noscript>Use your browser’s Print command for full page printing.</noscript>
@else
    <button class="btn btn-primary" type="button" onclick="window.print()">Print</button>
@endif
