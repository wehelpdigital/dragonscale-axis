{{--
    CRM > Email flows: the CRM's tabs, then one pill per company of ours (its flows switched on).
    $a (the audience), $companies (CrmFlows::nav()).
--}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <ul class="nav nav-pills">
        <li class="nav-item"><a class="nav-link" href="{{ route('crm.contacts') }}"><i class="bx bx-group me-1"></i>Contacts</a></li>
        <li class="nav-item"><a class="nav-link active" href="{{ route('crm.flows') }}" aria-current="page"><i class="bx bx-envelope me-1"></i>Email flows</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('crm.fields') }}"><i class="bx bx-purchase-tag-alt me-1"></i>Fields &amp; tags</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('crm.settings') }}"><i class="bx bx-cog me-1"></i>Settings</a></li>
    </ul>
</div>
<div class="card">
    <div class="card-body py-3">
        <div class="d-flex flex-wrap align-items-center gap-2" role="navigation" aria-label="Companies">
            <span class="text-secondary small me-1">Company:</span>
            @foreach ($companies as $c)
                <a href="{{ $c['url'] }}" class="btn btn-sm {{ $c['key'] === $a['key'] ? 'btn-dark' : 'btn-light' }}" @if ($c['key'] === $a['key']) aria-current="page" @endif>
                    <span class="d-inline-block rounded-circle me-1 align-middle" style="width:.6rem;height:.6rem;background: {{ $c['color'] }}" aria-hidden="true"></span>{{ $c['name'] }}
                    @if ($c['on'])<span class="badge bg-success ms-1" title="Flows switched on">{{ $c['on'] }} on</span>@endif
                </a>
            @endforeach
        </div>
        <p class="text-dark small mb-0 mt-2"><i class="bx bx-info-circle text-primary me-1"></i>These go to {{ $a['name'] }}'s contacts in the CRM, from {{ $a['name'] }}'s own mailbox when it has one. They share that mailbox with Lead Finder's cold emails, so keep the daily limit low (Settings).</p>
    </div>
</div>
