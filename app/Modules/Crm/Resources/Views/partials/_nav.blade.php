{{-- The CRM's tabs. $tab: contacts | flows | fields | settings --}}
<ul class="nav nav-pills crm-nav mb-3" role="navigation" aria-label="CRM">
    <li class="nav-item"><a class="nav-link {{ $tab === 'contacts' ? 'active' : '' }}" href="{{ route('crm.contacts') }}" @if ($tab === 'contacts') aria-current="page" @endif><i class="bx bx-group me-1"></i>Contacts</a></li>
    <li class="nav-item"><a class="nav-link {{ $tab === 'flows' ? 'active' : '' }}" href="{{ route('crm.flows') }}"><i class="bx bx-envelope me-1"></i>Email flows</a></li>
    <li class="nav-item"><a class="nav-link {{ $tab === 'fields' ? 'active' : '' }}" href="{{ route('crm.fields') }}" @if ($tab === 'fields') aria-current="page" @endif><i class="bx bx-purchase-tag-alt me-1"></i>Fields &amp; tags</a></li>
    <li class="nav-item"><a class="nav-link {{ $tab === 'settings' ? 'active' : '' }}" href="{{ route('crm.settings') }}" @if ($tab === 'settings') aria-current="page" @endif><i class="bx bx-cog me-1"></i>Settings</a></li>
</ul>
