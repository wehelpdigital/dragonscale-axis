{{-- The account type and, for a sub account, the modules it opens (2027-01-02, config/modules.php, App\Support\ModuleAccess).
     $type: "admin" | "sub"; $ticked: the module keys ticked; $self: true on the signed-in admin's own account (it stays an admin). --}}
@php
    $type = $type ?? 'admin';
    $ticked = (array) ($ticked ?? []);
    $self = $self ?? false;
    $groups = \App\Support\ModuleAccess::grouped();
@endphp
<div class="mb-4 p-3 rounded" style="background:#f8fafc; border:1px solid #e6e8ec;" id="accessBox">
    <label class="form-label text-dark fw-semibold mb-2"><i class="bx bx-shield-quarter me-1 text-primary" aria-hidden="true"></i>Account type</label>
    <div class="d-flex flex-wrap gap-3 mb-2">
        <div class="form-check">
            <input class="form-check-input" type="radio" name="accountType" id="accountTypeAdmin" value="admin" {{ $type !== 'sub' ? 'checked' : '' }}>
            <label class="form-check-label text-dark" for="accountTypeAdmin"><strong>Admin</strong>: every part of DS AXIS, and the accounts</label>
        </div>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="accountType" id="accountTypeSub" value="sub" {{ $type === 'sub' ? 'checked' : '' }} {{ $self ? 'disabled' : '' }}>
            <label class="form-check-label text-dark" for="accountTypeSub"><strong>Sub account</strong>: only the parts ticked below</label>
        </div>
    </div>
    @if ($self)
        <small class="text-secondary d-block">This is your own account: it stays an Admin, so you can always manage the accounts.</small>
    @endif

    <div id="moduleBox" class="{{ $type === 'sub' ? '' : 'd-none' }} mt-3">
        <p class="text-secondary small mb-2">A sub account sees only these in the sidebar; every other page is closed to it. Its Studio, SEO Manager and Lead Finder data are its own.</p>
        <div class="row g-3">
            @foreach ($groups as $section => $items)
                <div class="col-md-6">
                    <div class="border rounded p-2 h-100 bg-white">
                        <div class="text-dark fw-semibold small text-uppercase mb-1">{{ $section }}</div>
                        @foreach ($items as $key => $item)
                            @if (!empty($item['children']))
                                <div class="form-check mt-1">
                                    <input class="form-check-input vd-parent" type="checkbox" id="mod-{{ $key }}" data-parent="{{ $key }}"
                                        {{ count(array_intersect(array_keys($item['children']), $ticked)) === count($item['children']) ? 'checked' : '' }}>
                                    <label class="form-check-label text-dark fw-semibold" for="mod-{{ $key }}">{{ $item['label'] }} <span class="text-secondary fw-normal">(all its parts)</span></label>
                                </div>
                                <div class="ps-4">
                                    @foreach ($item['children'] as $ck => $child)
                                        <div class="form-check">
                                            <input class="form-check-input mod-box" type="checkbox" name="modules[]" value="{{ $ck }}" id="mod-{{ str_replace('.', '-', $ck) }}" data-of="{{ $key }}" {{ in_array($ck, $ticked, true) ? 'checked' : '' }}>
                                            <label class="form-check-label text-dark" for="mod-{{ str_replace('.', '-', $ck) }}">{{ $child['label'] }}</label>
                                            <small class="text-secondary d-block">{{ $child['about'] ?? '' }}</small>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <div class="form-check mt-1">
                                    <input class="form-check-input mod-box" type="checkbox" name="modules[]" value="{{ $key }}" id="mod-{{ $key }}" {{ in_array($key, $ticked, true) ? 'checked' : '' }}>
                                    <label class="form-check-label text-dark" for="mod-{{ $key }}">{{ $item['label'] }}</label>
                                    <small class="text-secondary d-block">{{ $item['about'] ?? '' }}</small>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>
<script>
(function () {
    function sync() {
        var sub = document.getElementById('accountTypeSub');
        document.getElementById('moduleBox').classList.toggle('d-none', !(sub && sub.checked));
    }
    document.querySelectorAll('input[name="accountType"]').forEach(function (r) { r.addEventListener('change', sync); });
    document.querySelectorAll('.vd-parent').forEach(function (p) {
        p.addEventListener('change', function () {
            document.querySelectorAll('.mod-box[data-of="' + p.dataset.parent + '"]').forEach(function (c) { c.checked = p.checked; });
        });
    });
    document.querySelectorAll('.mod-box[data-of]').forEach(function (c) {
        c.addEventListener('change', function () {
            var all = document.querySelectorAll('.mod-box[data-of="' + c.dataset.of + '"]');
            var on = Array.prototype.filter.call(all, function (x) { return x.checked; }).length;
            var p = document.querySelector('.vd-parent[data-parent="' + c.dataset.of + '"]');
            if (p) { p.checked = on === all.length; p.indeterminate = on > 0 && on < all.length; }
        });
        c.dispatchEvent(new Event('change'));
    });
})();
</script>
