<nav x-data="{ open: false }" class="bg-[#050d24] border-b border-slate-700">
    <!-- Primary Navigation Menu -->
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-16">

            <div class="flex">
                
                <!-- Logo -->
                <div class="shrink-0 flex items-center" title="Dashboard">
                   <a href="{{ route('dashboard') }}" class="flex items-center gap-3">
                       <x-application-mark class="block h-10 w-10 rounded-lg object-cover" />
                       <span class="hidden lg:flex flex-col items-center leading-none">
                            <span class="font-['Cinzel'] text-xl font-semibold uppercase tracking-[0.12em]
                                         bg-gradient-to-b from-[#f4f1ed] via-[#c9c3bd] to-[#8c8782]
                                         bg-clip-text text-transparent">
                                Blue Diamond
                            </span>
                            <span class="mt-1 font-['Cinzel'] text-[9px] uppercase tracking-[0.55em] text-[#c9c3bd]">
                                Hotel
                            </span>
                        </span>
                   </a>
                </div>

                <!-- Navigation Links -->
                <div class="hidden space-x-4 sm:-my-px sm:ms-10 sm:flex">

                    {{-- Dashboard page --}}
                    <x-icon-nav-link href="{{ route('dashboard') }}" :active="request()->routeIs('dashboard')" label="Dashboard">
                        <x-heroicon-o-home class="h-6 w-6" />
                    </x-icon-nav-link>

                    {{-- staff page --}}
                    @hasanyrole('owner|general-manager')
                        <x-icon-nav-link href="{{ route('staff.index') }}" :active="request()->routeIs('staff.*')" label="Staff">
                            <x-heroicon-o-users class="h-6 w-6" />
                        </x-icon-nav-link>
                    @endhasanyrole

                    {{-- room-type, rooms and rate plans --}}
                    @hasanyrole('owner|general-manager|receptionist|cashier|housekeeping|maintenance')
                        <x-icon-nav-link href="{{ route('room-types.index') }}" :active="request()->routeIs('room-types.*')" label="Room types">
                            <x-heroicon-o-rectangle-group class="h-6 w-6" />
                        </x-icon-nav-link>
                    
                        <x-icon-nav-link href="{{ route('rooms.index') }}" :active="request()->routeIs('rooms.*')" label="Rooms">
                            <x-heroicon-o-key class="h-6 w-6" />
                        </x-icon-nav-link>
                    
                        <x-icon-nav-link href="{{ route('rate-plans.index') }}" :active="request()->routeIs('rate-plans.*')" label="Rate plans">
                            <x-heroicon-o-banknotes class="h-6 w-6" />
                        </x-icon-nav-link>
                    @endhasanyrole

                    {{-- Price and Booking Management --}}
                     @hasanyrole('owner|general-manager|receptionist|cashier')
                        <x-icon-nav-link href="{{ route('price-quote.index') }}" :active="request()->routeIs('price-quote.*')" label="Price quote">
                            <x-heroicon-o-calculator class="h-6 w-6" />
                        </x-icon-nav-link>
                    
                        <x-icon-nav-link href="{{ route('bookings.index') }}" :active="request()->routeIs('bookings.*')" label="Bookings">
                            <x-heroicon-o-calendar-days class="h-6 w-6" />
                        </x-icon-nav-link>

                        <x-icon-nav-link href="{{ route('guests.index') }}" :active="request()->routeIs('guests.*')" label="Guests">
                            <x-heroicon-o-identification class="h-6 w-6" />
                        </x-icon-nav-link>
                    @endhasanyrole

                    {{-- Waitlist Management --}}
                    @hasanyrole('owner|general-manager|receptionist')

                        <x-icon-nav-link href="{{ route('waitlist.index') }}" :active="request()->routeIs('waitlist.*')" label="Waitlist">
                            <x-heroicon-o-queue-list class="h-6 w-6" />
                        </x-icon-nav-link>

                        <x-icon-nav-link href="{{ route('front-desk.index') }}" :active="request()->routeIs('front-desk.*')" label="Front desk">
                            <x-heroicon-o-building-office class="h-6 w-6" />
                        </x-icon-nav-link>
                        
                    @endhasanyrole

                </div>
            </div>

            <div class="hidden sm:flex sm:items-center sm:ms-6">
                <!-- Teams Dropdown -->
                @if (Laravel\Jetstream\Jetstream::hasTeamFeatures())
                    <div class="ms-3 relative">
                        <x-dropdown align="right" width="60">
                            <x-slot name="trigger">
                                <span class="inline-flex rounded-md">
                                    <button type="button" class="inline-flex items-center px-3 py-2 border border-transparent text-sm leading-4 font-medium rounded-md text-gray-500 bg-white hover:text-gray-700 focus:outline-none focus:bg-gray-50 active:bg-gray-50 transition ease-in-out duration-150">
                                        {{ Auth::user()->currentTeam->name }}

                                        <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 15L12 18.75 15.75 15m-7.5-6L12 5.25 15.75 9" />
                                        </svg>
                                    </button>
                                </span>
                            </x-slot>

                            <x-slot name="content">
                                <div class="w-60">
                                    <!-- Team Management -->
                                    <div class="block px-4 py-2 text-xs text-gray-400">
                                        {{ __('Manage Team') }}
                                    </div>

                                    <!-- Team Settings -->
                                    <x-dropdown-link href="{{ route('teams.show', Auth::user()->currentTeam->id) }}">
                                        {{ __('Team Settings') }}
                                    </x-dropdown-link>

                                    @can('create', Laravel\Jetstream\Jetstream::newTeamModel())
                                        <x-dropdown-link href="{{ route('teams.create') }}">
                                            {{ __('Create New Team') }}
                                        </x-dropdown-link>
                                    @endcan

                                    <!-- Team Switcher -->
                                    @if (Auth::user()->allTeams()->count() > 1)
                                        <div class="border-t border-gray-200"></div>

                                        <div class="block px-4 py-2 text-xs text-gray-400">
                                            {{ __('Switch Teams') }}
                                        </div>

                                        @foreach (Auth::user()->allTeams() as $team)
                                            <x-switchable-team :team="$team" />
                                        @endforeach
                                    @endif
                                </div>
                            </x-slot>
                        </x-dropdown>
                    </div>
                @endif

                <!-- Settings Dropdown -->
                <div class="ms-3 relative">
                    <x-dropdown align="right" width="48">
                        <x-slot name="trigger">
                            @if (Laravel\Jetstream\Jetstream::managesProfilePhotos())
                                <button class="flex text-sm border-2 border-transparent rounded-full focus:outline-none focus:border-gray-300 transition">
                                    <img class="size-8 rounded-full object-cover" src="{{ Auth::user()->profile_photo_url }}" alt="{{ Auth::user()->name }}" />
                                </button>
                            @else
                                <span class="inline-flex rounded-md">
                                    <button type="button" class="inline-flex items-center px-3 py-2 border border-transparent text-sm leading-4 font-medium rounded-md text-gray-500 bg-white hover:text-gray-700 focus:outline-none focus:bg-gray-50 active:bg-gray-50 transition ease-in-out duration-150">
                                        {{ Auth::user()->name }}

                                        <svg class="ms-2 -me-0.5 size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                                        </svg>
                                    </button>
                                </span>
                            @endif
                        </x-slot>

                        <x-slot name="content">
                            <!-- Account Management -->
                            <div class="block px-4 py-2 text-xs text-gray-400">
                                {{ __('Manage Account') }}
                            </div>

                            <x-dropdown-link href="{{ route('profile.show') }}">
                                {{ __('Profile') }}
                            </x-dropdown-link>

                            @if (Laravel\Jetstream\Jetstream::hasApiFeatures())
                                <x-dropdown-link href="{{ route('api-tokens.index') }}">
                                    {{ __('API Tokens') }}
                                </x-dropdown-link>
                            @endif


                            <div class="border-t border-gray-200">

                                @hasanyrole('owner|general-manager')
                                    <div class="border-t border-gray-200"></div>

                                    <div class="block px-4 py-2 text-xs text-gray-400">
                                        {{ __('Administration') }}
                                    </div>
                                
                                    <x-dropdown-link href="{{ route('audit.index') }}">
                                        <span class="flex items-center gap-2">
                                            <x-heroicon-o-clipboard-document-list class="h-4 w-4" /> {{ __('Audit log') }}
                                        </span>
                                    </x-dropdown-link>
                                
                                    <x-dropdown-link href="{{ route('settings.index') }}">
                                        <span class="flex items-center gap-2">
                                            <x-heroicon-o-cog-6-tooth class="h-4 w-4" /> {{ __('Settings') }}
                                        </span>
                                    </x-dropdown-link>
                                
                                    <x-dropdown-link href="{{ route('promo-codes.index') }}">
                                        <span class="flex items-center gap-2">
                                            <x-heroicon-o-ticket class="h-4 w-4" /> {{ __('Promo codes') }}
                                        </span>
                                    </x-dropdown-link>
                                @endhasanyrole

                            </div>

                            <!-- Authentication -->
                            <form method="POST" action="{{ route('logout') }}" x-data>
                                @csrf

                                <x-dropdown-link href="{{ route('logout') }}"
                                         @click.prevent="$root.submit();">
                                    {{ __('Log Out') }}
                                </x-dropdown-link>
                            </form>
                        </x-slot>
                    </x-dropdown>
                </div>
            </div>

            <!-- Hamburger -->
            <div class="-me-2 flex items-center sm:hidden">
                <button @click="open = ! open" class="inline-flex items-center justify-center p-2 rounded-md text-gray-400 hover:text-gray-500 hover:bg-gray-100 focus:outline-none focus:bg-gray-100 focus:text-gray-500 transition duration-150 ease-in-out">
                    <svg class="size-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                        <path :class="{'hidden': open, 'inline-flex': ! open }" class="inline-flex" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                        <path :class="{'hidden': ! open, 'inline-flex': open }" class="hidden" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        </div>
    </div>

    <!-- Responsive Navigation Menu -->
    <div :class="{'block': open, 'hidden': ! open}" class="hidden sm:hidden">
        <div class="pt-2 pb-3 space-y-1">
            <x-responsive-nav-link href="{{ route('dashboard') }}" :active="request()->routeIs('dashboard')">
                {{ __('Dashboard') }}
            </x-responsive-nav-link>
        </div>

        <!-- Responsive Settings Options -->
        <div class="pt-4 pb-1 border-t border-gray-200">
            <div class="flex items-center px-4">
                @if (Laravel\Jetstream\Jetstream::managesProfilePhotos())
                    <div class="shrink-0 me-3">
                        <img class="size-10 rounded-full object-cover" src="{{ Auth::user()->profile_photo_url }}" alt="{{ Auth::user()->name }}" />
                    </div>
                @endif

                <div>
                    <div class="font-medium text-base text-gray-800">{{ Auth::user()->name }}</div>
                    <div class="font-medium text-sm text-gray-500">{{ Auth::user()->email }}</div>
                </div>
            </div>

            <div class="mt-3 space-y-1">
                <!-- Account Management -->
                <x-responsive-nav-link href="{{ route('profile.show') }}" :active="request()->routeIs('profile.show')">
                    {{ __('Profile') }}
                </x-responsive-nav-link>

                @if (Laravel\Jetstream\Jetstream::hasApiFeatures())
                    <x-responsive-nav-link href="{{ route('api-tokens.index') }}" :active="request()->routeIs('api-tokens.index')">
                        {{ __('API Tokens') }}
                    </x-responsive-nav-link>
                @endif

                <!-- Authentication -->
                <form method="POST" action="{{ route('logout') }}" x-data>
                    @csrf

                    <x-responsive-nav-link href="{{ route('logout') }}"
                                   @click.prevent="$root.submit();">
                        {{ __('Log Out') }}
                    </x-responsive-nav-link>
                </form>

                <!-- Team Management -->
                @if (Laravel\Jetstream\Jetstream::hasTeamFeatures())
                    <div class="border-t border-gray-200"></div>

                    <div class="block px-4 py-2 text-xs text-gray-400">
                        {{ __('Manage Team') }}
                    </div>

                    <!-- Team Settings -->
                    <x-responsive-nav-link href="{{ route('teams.show', Auth::user()->currentTeam->id) }}" :active="request()->routeIs('teams.show')">
                        {{ __('Team Settings') }}
                    </x-responsive-nav-link>

                    @can('create', Laravel\Jetstream\Jetstream::newTeamModel())
                        <x-responsive-nav-link href="{{ route('teams.create') }}" :active="request()->routeIs('teams.create')">
                            {{ __('Create New Team') }}
                        </x-responsive-nav-link>
                    @endcan

                    <!-- Team Switcher -->
                    @if (Auth::user()->allTeams()->count() > 1)
                        <div class="border-t border-gray-200"></div>

                        <div class="block px-4 py-2 text-xs text-gray-400">
                            {{ __('Switch Teams') }}
                        </div>

                        @foreach (Auth::user()->allTeams() as $team)
                            <x-switchable-team :team="$team" component="responsive-nav-link" />
                        @endforeach
                    @endif
                @endif
            </div>
        </div>
    </div>
</nav>
