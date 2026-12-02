{{--
    Admin (Warden) page layout — the frame every admin page sits inside.

    How it works: each admin page extends this layout and fills in its
    'title' and 'content' sections. This file draws:
      1. the left sidebar: logo, menu links with live badges, profile link, sign out;
      2. the blue "hero" header with today's date and the page title
         (on the dashboard: a "Good morning, <name>" greeting instead);
      3. a one-time status message (session('status')) set by the controller
         after a save, e.g. "Account status updated.";
      4. the page's own content;
      5. shared scripts: badge refresh, confirm popups, password popup.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Dashboard') · CustodiCore Admin</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
@include('partials.favicon')
</head>
<body class="min-h-screen bg-background text-text-primary">
    <div class="flex min-h-screen flex-col lg:flex-row">
        {{-- Sidebar: white, text-only buttons, teal when active (same as the Record Officer sidebar) --}}
        <aside class="cc-sidebar flex w-[210px] shrink-0 flex-col border-r border-border bg-white px-[12px] py-4">
            <div class="flex items-center gap-[10px] px-2 pb-[14px] pt-[4px]">
                <img src="{{ asset('images/bjmp-logo.png') }}" alt="BJMP logo" class="h-[38px] w-[38px] shrink-0 object-contain"
                     onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                <div style="display:none;" class="flex h-[34px] w-[34px] shrink-0 items-center justify-center rounded-button bg-primary-navy text-body font-bold text-white">CC</div>
                <div>
                    <p class="text-card-title leading-tight text-primary-navy">CustodiCore</p>
                    <p class="text-[10px] font-semibold uppercase tracking-[0.04em] text-text-secondary">BJMP Admin</p>
                </div>
            </div>
            @include('partials.menu-toggle', ['class' => 'cc-menu-toggle'])

            {{-- Badges (AdminNavBadges): live counts, always blue; refreshed every 30 seconds below.
                 $links lists the menu items: 'route' is where it goes, 'key' matches the
                 badge from AdminNavBadges, and 'also' keeps the item highlighted on its
                 sub-pages (e.g. a single PDL's profile keeps "PDL Records" active).
                 Settings is only added for the Warden role. --}}
            @php
                $links = [
                    ['route' => 'admin.dashboard', 'label' => 'Dashboard', 'key' => 'dashboard'],
                    ['route' => 'admin.users.index', 'label' => 'Staff Accounts', 'key' => 'users'],
                    ['route' => 'admin.pdls.index', 'label' => 'PDL Records', 'key' => 'pdls', 'also' => 'admin.pdls.*'],
                    ['route' => 'admin.visitors.index', 'label' => 'Visitor Records', 'key' => 'visitors', 'also' => 'admin.visitors.*'],
                    ['route' => 'admin.checkins.index', 'label' => 'Visit Log', 'key' => 'checkins'],
                    ['route' => 'admin.audit.index', 'label' => 'Activity History', 'key' => 'audit'],
                ];
                if (auth()->user()->isRole('System Administrator/Warden')) {
                    $links[] = ['route' => 'admin.settings.index', 'label' => 'Settings', 'key' => 'settings', 'also' => 'admin.settings.*'];
                }
                $adminBadges = app(\App\Services\AdminNavBadges::class)->all();
            @endphp
            <nav class="mt-[6px] flex flex-col gap-[2px]" data-admin-badges-url="{{ route('admin.nav-badges') }}">
                @foreach ($links as $link)
                    <a href="{{ route($link['route']) }}" data-nav="{{ $link['key'] }}"
                       class="cc-nav-link {{ request()->routeIs($link['route']) || (isset($link['also']) && request()->routeIs($link['also'])) ? 'cc-nav-link-active' : '' }}">
                        <span>{{ $link['label'] }}</span>
                        @include('admin.partials.nav-badge', ['badge' => $adminBadges[$link['key']] ?? null])
                    </a>
                @endforeach
            </nav>

            <div class="mt-auto flex flex-col gap-[14px]">
                <a href="{{ route('account.profile') }}" title="My profile and picture" class="flex items-center gap-[10px] border-t border-border pt-[14px] transition hover:opacity-80">
                    @include('admin.partials.avatar', ['name' => auth()->user()->displayName(), 'size' => 'h-8 w-8', 'color' => 'bg-primary-navy', 'photo' => auth()->user()->staffProfile?->photoUrl()])
                    <div class="min-w-0">
                        <p class="truncate text-body font-semibold leading-tight">{{ auth()->user()->displayName() }}</p>
                        <p class="text-[11px] text-text-secondary">{{ \App\Models\Role::label(auth()->user()->role?->role_name) }}</p>
                    </div>
                </a>
                <form method="POST" action="{{ route('logout') }}"
                      data-confirm="Are you sure you want to sign out of CustodiCore?"
                      data-confirm-title="Sign out" data-confirm-ok="Yes, sign out" data-confirm-cancel="No">
                    @csrf
                    <button type="submit" class="w-full px-[10px] text-left text-body font-medium text-[#4b5568]">Sign out</button>
                </form>
            </div>
        </aside>

        {{-- Main column --}}
        <div class="flex min-h-screen min-w-0 flex-1 flex-col">
            {{-- $isHome: are we on the dashboard? $firstName: for the greeting — the
                 profile's first name, or else the first word of the display name. --}}
            @php
                $isHome = request()->routeIs('admin.dashboard');
                $me = auth()->user();
                $firstName = $me->staffProfile?->first_name ?: (preg_split('/\s+/', trim($me->displayName()))[0] ?? 'there');
            @endphp
            {{-- Gradient hero: date + page title (the dashboard home gets a greeting instead). --}}
            <header class="cc-hero {{ $isHome ? 'cc-hero-home' : '' }}">
                <p class="text-metadata text-white/85">{{ now()->format('l, j F Y') }}</p>
                @if ($isHome)
                    <h1 id="greeting" class="mt-xs text-[24px] font-bold leading-tight">Welcome back, {{ $firstName }}</h1>
                    <p class="mt-xs text-body text-white/90">Here is what is happening at the facility today.</p>
                @else
                    <h1 class="mt-xs text-[24px] font-bold leading-tight">@yield('title', 'Dashboard')</h1>
                @endif
            </header>

            <main class="cc-main relative flex-1 space-y-md px-6 pb-[18px] {{ $isHome ? '-mt-14' : '-mt-8' }}">
                @if (session('status'))
                    <div class="cc-card border-l-4 border-l-info">
                        {{ session('status') }}
                    </div>
                @endif

                @yield('content')
            </main>
        </div>
    </div>

    @if ($isHome ?? false)
        <script>
            // Greeting by the visitor's own clock (the server may be in another timezone).
            (function () {
                var h = new Date().getHours();
                var g = h < 12 ? 'Good morning' : (h < 18 ? 'Good afternoon' : 'Good evening');
                var el = document.getElementById('greeting');
                if (el) { el.textContent = g + ', ' + @json($firstName); }
            })();
        </script>
    @endif

    {{-- Chart.js is bundled via resources/js/app.js (see @vite above), which
         exposes it as window.Chart. That app.js module tag is deferred, so
         any script in @stack('scripts') below must wait for
         DOMContentLoaded before touching window.Chart — see dashboard's
         script block for the pattern. --}}
    @stack('scripts')

    <style>
        /* Admin sidebar badges: one blue pill at the end of the menu item. */
        .cc-admin-badge { margin-left: auto; min-width: 20px; height: 20px; padding: 0 6px; box-sizing: border-box; border-radius: 9999px; background: #DBEAFE; color: #1D4ED8; font-size: 11px; font-weight: 700; line-height: 20px; text-align: center; cursor: pointer; }
        .cc-admin-badge:hover { background: #BFDBFE; }
    </style>
    {{-- Live sidebar badges.
         How it works: every 30 seconds (and when the tab becomes visible again)
         the browser calls GET admin/nav-badges, which returns ready-made badge
         HTML per menu key. For each key the old badge is removed and the new one
         (if any) is added to the end of that menu link. A hidden tab skips the
         refresh so it does not load the server for nothing. --}}
    <script>
        (function () {
            var nav = document.querySelector('[data-admin-badges-url]');
            if (!nav) return;

            // Clicking a badge opens the items it counts; the menu name still opens the page.
            nav.addEventListener('click', function (e) {
                var badge = e.target.closest('.cc-admin-badge[data-href]');
                if (!badge) return;
                e.preventDefault();
                location.href = badge.dataset.href;
            });

            function refresh() {
                if (document.hidden) return;
                fetch(nav.dataset.adminBadgesUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (badges) {
                        if (!badges) return;
                        Object.keys(badges).forEach(function (key) {
                            var link = nav.querySelector('[data-nav="' + key + '"]');
                            if (!link) return;
                            var old = link.querySelector('.cc-admin-badge');
                            if (old) old.remove();
                            if (badges[key]) link.insertAdjacentHTML('beforeend', badges[key]);
                        });
                    })
                    .catch(function () {});
            }

            setInterval(refresh, 30000);
            document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
        })();
    </script>

    {{-- "Are you sure? Yes / No" popup for every admin form marked data-confirm (sign out,
         resend invite, ...). Replaces the browser's plain confirm box on these pages. --}}
    @include('partials.action-confirm')

    {{-- "Enter your password to finish" popup for forms marked data-password-confirm. --}}
    @include('partials.password-confirm', ['banner' => true])
</body>
</html>
