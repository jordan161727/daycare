@extends('layouts.app')
@section('title', 'Roles & permissions')
@section('content')
{{-- Roles & permissions (Dec 2026, App\Services\Permissions).

     What each role gets by default. A person's own changes are made on their
     staff record (Access tab) and win over this. Director has everything and
     is shown for reference only. Owner-only rows can never be ticked: they
     are the keys to the building (passwords, roles, pay, Settings). --}}
@php
    use App\Services\Permissions;
    use App\Services\StaffRoles;
    // Teacher only on this table (Jordan, 22 Dec 2026): the Chores and
    // Kitchen columns were taken off. Those roles keep their defaults
    // (built-in, or as last saved); a person's own page still shows them.
    $roles = ['teacher'];
    $byArea = collect(Permissions::CATALOGUE)->groupBy(fn ($e) => $e[0], preserveKeys: true);
@endphp

<div class="mx-auto max-w-5xl lg:flex lg:gap-6">
    @include('settings.tabs')

    <div class="min-w-0 flex-1" x-data="rolePermissions(@js($defaults), @js(array_keys(Permissions::CATALOGUE)), @js(collect(Permissions::CATALOGUE)->map(fn ($e) => $e[1])))">
        <h1 class="text-2xl font-bold tracking-tight">Roles & permissions</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
            Pick an account to set what that person can do, or change what each role gets by default below. A person's own settings win over their role.
            Director can do everything.
        </p>
        @unless($canManage)
            <p class="mt-3 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800 dark:bg-amber-500/10 dark:text-amber-200" data-read-only>Only an administrator can change roles and permissions. You can read them here.</p>
        @endunless

        {{-- Every staff account (Jordan, 19 Dec 2026): set one person's
             permissions from here rather than from their staff record. --}}
        <section class="glass-card mt-6 rounded-2xl p-4 sm:p-6" x-data="{ q: '' }" data-accounts>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-lg font-bold">Accounts</h2>
                <input type="search" x-model="q" placeholder="Search accounts" aria-label="Search accounts"
                       class="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm sm:w-64 dark:border-white/10 dark:bg-night-900">
            </div>
            <ul class="mt-3 divide-y divide-slate-100 dark:divide-white/5">
                @foreach($accounts as $account)
                    @php($own = (int) ($changed[$account->id] ?? 0))
                    <li x-show="! q || @js(strtolower($account->name.' '.$account->rolesLabel())).includes(q.toLowerCase())" data-account="{{ $account->id }}">
                        <a href="{{ route('settings.permissions.person', $account) }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg px-2 py-2.5 transition hover:bg-slate-50 dark:hover:bg-white/5">
                            <span class="min-w-0 flex-1">
                                <span class="font-semibold">{{ $account->distinctName() }}</span>
                                @if($account->employment === 'INACTIVE')<span class="ml-1 text-xs font-semibold text-rose-700 dark:text-rose-300">Inactive</span>@endif
                                <span class="block text-xs text-slate-500 dark:text-slate-400">Works as: {{ $account->rolesLabel() }}</span>
                            </span>
                            @if($own > 0)
                                <span class="rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-semibold text-indigo-800 dark:bg-indigo-500/15 dark:text-indigo-200" data-own-changes>{{ $own }} {{ $own === 1 ? 'change' : 'changes' }} of their own</span>
                            @else
                                <span class="text-xs text-slate-500 dark:text-slate-400">Same as role</span>
                            @endif
                            <span class="text-sm font-semibold text-indigo-700 dark:text-indigo-300">{{ $canManage ? 'Set permissions →' : 'View →' }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>

        <h2 class="mt-8 text-lg font-bold">Role defaults</h2>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">What everyone working as each role gets, unless their own settings say otherwise.</p>

        <section class="glass-card mt-3 overflow-x-auto rounded-2xl p-4 sm:p-6">
            <table class="w-full min-w-[640px] text-sm" data-permission-matrix>
                <thead>
                    <tr class="border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-500 dark:border-white/10 dark:text-slate-400">
                        <th scope="col" class="px-3 py-2 font-semibold">Permission</th>
                        @foreach($roles as $role)
                            <th scope="col" class="w-24 px-2 py-2 text-center font-semibold" data-role-column="{{ $role }}">
                                {{ StaffRoles::label($role) }}
                                @if(isset($edited[$role]))<span class="block text-[10px] font-semibold normal-case tracking-normal text-indigo-600 dark:text-indigo-300" title="Changed from the built-in default">edited</span>@endif
                            </th>
                        @endforeach
                        <th scope="col" class="w-24 px-2 py-2 text-center font-semibold">Director</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($byArea as $area => $entries)
                        <tr><th colspan="{{ count($roles) + 2 }}" scope="colgroup" class="px-3 pb-1 pt-4 text-left text-xs font-bold uppercase tracking-wide text-indigo-700 dark:text-indigo-300">{{ Permissions::AREAS[$area] ?? $area }}</th></tr>
                        @foreach($entries as $key => $entry)
                            <tr class="border-b border-slate-100 last:border-0 dark:border-white/5" data-permission-row="{{ $key }}">
                                <td class="px-3 py-2.5">
                                    <span class="font-semibold">{{ $entry[1] }}</span>
                                    @unless($entry[5])<span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold uppercase text-slate-600 dark:bg-white/10 dark:text-slate-300">Owner only</span>@endunless
                                    <span class="block text-xs text-slate-500 dark:text-slate-400">{{ $entry[2] }}</span>
                                </td>
                                @foreach($roles as $role)
                                    <td class="px-2 py-2.5 text-center">
                                        @if($entry[5])
                                            <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                                   aria-label="{{ StaffRoles::label($role) }}: {{ $entry[1] }}"
                                                   x-model="now.{{ $role }}" value="{{ $key }}"
                                                   data-perm-box="{{ $role }}.{{ $key }}" @disabled(! $canManage)>
                                        @else
                                            <span class="text-slate-300 dark:text-slate-600" aria-label="Never">—</span>
                                        @endif
                                    </td>
                                @endforeach
                                <td class="px-2 py-2.5 text-center text-emerald-600 dark:text-emerald-400" aria-label="Always">✓</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </section>

        @if($canManage)
            <section class="glass-card mt-4 rounded-2xl p-4 sm:p-6">
                <div class="flex flex-wrap gap-2">
                    @foreach($roles as $role)
                        <button type="button" class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-40" x-on:click="ask(@js($role))" x-bind:disabled="changes(@js($role)).length === 0" data-save-role="{{ $role }}">
                            Save {{ StaffRoles::label($role) }}<span x-show="changes(@js($role)).length" x-text="' (' + changes(@js($role)).length + ')'"></span>
                        </button>
                    @endforeach
                </div>
                <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                    @foreach($roles as $role)
                        @if(isset($edited[$role]))
                            <form method="POST" action="{{ route('settings.permissions.update') }}" data-reset-role="{{ $role }}">
                                @csrf @method('PUT')
                                <input type="hidden" name="role" value="{{ $role }}"><input type="hidden" name="reset" value="1">
                                <button type="submit" class="font-semibold text-indigo-700 underline dark:text-indigo-300">Put {{ StaffRoles::label($role) }} back to the original</button>
                            </form>
                        @endif
                    @endforeach
                </div>

                {{-- The confirm: what changes, before anything is saved. --}}
                <form method="POST" action="{{ route('settings.permissions.update') }}" x-show="asking" x-cloak class="mt-4 rounded-xl border border-indigo-200 bg-indigo-50 p-4 dark:border-indigo-400/30 dark:bg-indigo-500/10" data-confirm-role>
                    @csrf @method('PUT')
                    <input type="hidden" name="role" x-bind:value="asking">
                    <template x-for="p in (asking ? now[asking] : [])" :key="p"><input type="hidden" name="permissions[]" x-bind:value="p"></template>
                    <p class="font-semibold">Save changes for everyone working as <span x-text="roleLabel(asking)"></span>?</p>
                    <ul class="mt-2 space-y-0.5 text-sm">
                        <template x-for="line in (asking ? changes(asking) : [])" :key="line"><li x-text="line"></li></template>
                    </ul>
                    <p class="mt-2 text-xs text-slate-600 dark:text-slate-300">People's own changes on their Access tab still win. They see it on their next click.</p>
                    <div class="mt-3 flex gap-2">
                        <button type="button" class="rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold transition hover:bg-slate-100 dark:border-white/10 dark:hover:bg-white/10" x-on:click="asking = null">Back</button>
                        <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-40">Save</button>
                    </div>
                </form>
            </section>
        @endif
    </div>
</div>

<script>
    function rolePermissions(saved, order, labels) {
        const copy = (o) => JSON.parse(JSON.stringify(o));
        return {
            saved: saved,
            now: copy(saved),
            asking: null,
            roleLabels: @js(collect(\App\Services\Permissions::ROLES)->mapWithKeys(fn ($r) => [$r => \App\Services\StaffRoles::label($r)])),
            roleLabel(r) { return this.roleLabels[r] || r; },
            changes(role) {
                const was = this.saved[role] || [], now = this.now[role] || [];
                const out = [];
                order.forEach((p) => {
                    if (now.includes(p) && !was.includes(p)) out.push('+ ' + labels[p]);
                    if (!now.includes(p) && was.includes(p)) out.push('− ' + labels[p]);
                });
                return out;
            },
            ask(role) { this.asking = role; },
        };
    }
</script>
@endsection
