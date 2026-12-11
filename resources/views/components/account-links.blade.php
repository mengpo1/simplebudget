{{-- What concerns the signed-in person rather than a heading of the application: in the menu of the user on
     a wide screen, at the end of the « Plus » panel on a narrow one. The same links, in the same order. --}}
<x-nav-link route="exports" icon="download">Exports</x-nav-link>
<x-nav-link route="profile.security" icon="lock">Sécurité</x-nav-link>
@can('admin')
    <x-nav-link route="admin.users" icon="settings">Administration</x-nav-link>
@endcan
<form method="POST" action="{{ route('logout') }}">
    @csrf
    <button type="submit"><x-icon name="log-out" />Se déconnecter</button>
</form>
