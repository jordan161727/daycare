{{-- One person's permissions (Dec 2026, App\Services\Permissions): the Access tab
     on the staff record and Settings › Roles & permissions › an account.
     Needs $person, $access (Permissions::accessFor), $accessChanges,
     $back ('staff' or 'settings') and $cancelUrl. Inside a .ch wrapper. --}}
            @php($P = \App\Services\Permissions::class)
            <form method="POST" action="{{ route('staff.permissions.update', $person) }}" style="padding: 20px 22px 24px; display: flex; flex-direction: column; gap: 14px;"
                  x-data="staffAccess({ saved: @js(collect($P::grantableKeys())->mapWithKeys(fn ($p) => [$p => $access['own'][$p] ?? 'default'])), labels: @js(collect($P::CATALOGUE)->map(fn ($e) => $e[1])), fromRole: @js($access['fromRole']), choices: @js($access['choices']), defaults: @js($access['defaults']), roleLabels: @js(collect($access['roles'])->mapWithKeys(fn ($r) => [$r => \App\Services\StaffRoles::label($r)])) })" data-access>
                @csrf @method('PUT')
                <input type="hidden" name="back" value="{{ $back }}">
                @php($permissionErrors = collect($errors->getMessages())->filter(fn ($m, $k) => $k === 'permissions' || str_starts_with($k, 'permissions.'))->flatten())
                @if($permissionErrors->isNotEmpty())
                    <div role="alert" style="padding: 10px 14px; border-radius: 12px; background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; font-size: 13px;" data-access-errors>
                        <b>Nothing was saved.</b>
                        <ul style="margin: 4px 0 0; padding-left: 18px;">@foreach($permissionErrors as $message)<li>{{ $message }}</li>@endforeach</ul>
                    </div>
                @endif
                <span style="font-size: 13px; line-height: 1.5;" class="muted">
                    What {{ $person->firstName() }} can do. Each role gives a starting set (<a href="{{ route('settings.permissions') }}" style="text-decoration: underline;">Settings › Roles &amp; permissions</a>); here you can <b style="color: #1c2130;">allow</b> an extra one or <b style="color: #1c2130;">remove</b> one of the role's, for {{ $person->firstName() }} only.
                    Works as: <b style="color: #1c2130;" data-works-as>{{ $person->rolesLabel() }}</b> — change that on <a href="{{ route('staff.show', [$person, 'tab' => 'details']) }}" style="text-decoration: underline;">Details</a>.
                </span>
                @if($access['director'])
                    <div style="padding: 10px 14px; border-radius: 12px; background: #eef2ff; font-size: 13px;" data-director-note>When {{ $person->firstName() }} works as <b>Director</b> they can do everything; the list below is for their other roles.</div>
                @endif
                @if($access['roles'] === [])
                    <div style="padding: 14px; border: 1px dashed #cfd3de; border-radius: 12px; font-size: 13px;" class="muted">{{ $person->firstName() }} only works as Director, which can do everything — nothing to set here.</div>
                @else
                @unless($access['canManage'])
                    <div style="padding: 10px 14px; border-radius: 12px; background: #fffbeb; color: #92400e; font-size: 13px; font-weight: 600;" data-read-only>Only an administrator can change permissions. You can read them here.</div>
                @endunless
                <div style="overflow-x: auto;">
                <table style="width: 100%; min-width: 560px; font-size: 13.5px; border-collapse: collapse;" data-access-table>
                    <thead><tr style="text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: #5f6676; border-bottom: 1px solid #e7e9f0;">
                        <th style="padding: 6px 8px;">Permission</th><th style="padding: 6px 8px; width: 150px;">From role</th><th style="padding: 6px 8px; width: 190px;">For {{ $person->firstName() }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach(collect($P::CATALOGUE)->groupBy(fn ($e) => $e[0], preserveKeys: true) as $area => $entries)
                        <tr><th colspan="3" style="text-align: left; padding: 14px 8px 4px; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: #4338ca;">{{ $P::AREAS[$area] ?? $area }}</th></tr>
                        @foreach($entries as $key => $entry)
                            <tr style="border-bottom: 1px solid #f0f1f5;" data-access-row="{{ $key }}">
                                <td style="padding: 8px;"><span style="font-weight: 600;">{{ $entry[1] }}</span><span class="muted" style="display: block; font-size: 12px;">{{ $entry[2] }}</span></td>
                                <td style="padding: 8px;" class="muted">
                                    @if(! $entry[5]) Director only
                                    @elseif($access['fromRole'][$key] !== []) ✓ {{ collect($access['fromRole'][$key])->map(fn ($r) => \App\Services\StaffRoles::label($r))->join(', ') }}
                                    @else — @endif
                                </td>
                                <td style="padding: 8px;">
                                    @if($entry[5])
                                        <select class="inp" name="permissions[{{ $key }}]" x-model="now[@js($key)]" style="width: 100%;" @disabled(! $access['canManage']) aria-label="{{ $entry[1] }} for {{ $person->firstName() }}" data-access-select="{{ $key }}">
                                            {{-- Only the choices that change something (QA, 19 Dec 2026). --}}
                                            @php($giving = $access['fromRole'][$key])
                                            <option value="default">Same as role ({{ $giving === [] ? 'no' : (count($giving) === count($access['roles']) ? 'yes' : 'yes as '.collect($giving)->map(fn ($r) => \App\Services\StaffRoles::label($r))->join(', ')) }})</option>
                                            @if(in_array('allow', $access['choices'][$key] ?? [], true))<option value="allow">Allowed</option>@endif
                                            @if(in_array('remove', $access['choices'][$key] ?? [], true))<option value="remove">Removed</option>@endif
                                        </select>
                                    @else
                                        <span class="muted" style="font-size: 12px;">Can't be given</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
                </div>
                {{-- Worked out again as the selects change (QA, 19 Dec 2026);
                     the server's figures are the starting text. --}}
                <div style="font-size: 13px;" data-access-summary>
                    {{-- x-show on a plain wrapper: it drops an inline display. --}}
                    <div x-show="changes().length" x-cloak style="margin-bottom: 4px;" data-access-preview><span style="padding: 1px 8px; border-radius: 999px; background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700;">Preview — not saved yet</span></div>
                    @foreach($access['effective'] as $role => $list)
                        <div data-access-summary-role="{{ $role }}">As <b>{{ \App\Services\StaffRoles::label($role) }}</b> <span x-text="changes().length ? 'after saving' : 'today'">today</span>: <span x-text="summary(@js($role))">can do {{ count($list) }} of {{ count($P::grantableKeys()) }} — {{ collect($list)->map(fn ($p) => $P::label($p))->join(', ') ?: 'nothing on this list' }}.</span></div>
                    @endforeach
                </div>
                @if($accessChanges->isNotEmpty())
                    <div id="access-changes" style="border-top: 1px solid #f0f1f5; padding-top: 10px; display: flex; flex-direction: column; gap: 6px; font-size: 13px;" data-access-history>
                        {{-- The center's time (config app.timezone), named, so an admin abroad isn't misled. --}}
                        <b style="font-size: 13px;">Access changes <span class="muted" style="font-weight: 400; font-size: 12px;" data-access-timezone>· center time ({{ now(\App\Services\CentreSettings::timezone())->format('T') }})</span></b>
                        @foreach($accessChanges as $change)
                            <div data-access-change="{{ $change->outcome }}"><span class="muted">{{ $change->created_at->timezone(\App\Services\CentreSettings::timezone())->format('M j, Y g:i A T') }}</span> · {{ $change->label() }}@if($change->detail) ({{ $change->detail }})@endif · by {{ $change->by?->name ?? 'a director' }}</div>
                        @endforeach
                    </div>
                @endif
                @if($access['canManage'])
                <div x-show="asking" x-cloak style="padding: 14px; border: 1px solid #c7d2fe; background: #eef2ff; border-radius: 12px; font-size: 13.5px;" data-access-confirm>
                    <b>Save changes for {{ $person->firstName() }}?</b>
                    <ul style="margin: 6px 0 0; padding-left: 0; list-style: none;"><template x-for="line in changes()" :key="line"><li x-text="line"></li></template></ul>
                    <span class="muted" style="display: block; margin-top: 6px; font-size: 12px;">They'll see it on their next click.</span>
                    <div style="display: flex; gap: 8px; margin-top: 10px;"><button type="button" class="btn" @click="asking = false">Back</button><button type="submit" class="btn pri" data-access-save>Save</button></div>
                </div>
                <div x-show="! asking" style="display: flex; justify-content: flex-end; gap: 8px;">
                    <a class="btn" href="{{ $cancelUrl }}">Cancel</a>
                    <button type="button" class="btn pri" @click="asking = true" :disabled="changes().length === 0" data-access-review>Review &amp; save<span x-show="changes().length" x-text="' (' + changes().length + ')'"></span></button>
                </div>
                @endif
                @endif
            </form>
            @once
            <script>
                function staffAccess(o) {
                    // An allow the roles give anyway, or a remove of something
                    // they don't, is "Same as role": never counted as a change.
                    const norm = (p, v) => ((o.choices[p] || []).indexOf(v) >= 0 ? v : 'default');
                    const saved = {};
                    Object.keys(o.saved).forEach((p) => { saved[p] = norm(p, o.saved[p]); });
                    return {
                        saved: saved, now: Object.assign({}, saved), asking: false,
                        changes() {
                            const out = [];
                            Object.keys(this.now).forEach((p) => {
                                const v = norm(p, this.now[p]);
                                if (v === this.saved[p]) return;
                                if (v === 'allow') out.push('+ ' + o.labels[p]);
                                else if (v === 'remove') out.push('− ' + o.labels[p]);
                                else out.push('↺ ' + o.labels[p] + ' — back to role (' + ((o.fromRole[p] || []).length ? 'yes' : 'no') + ')');
                            });
                            return out;
                        },
                        // Same rule as Permissions::has(): own change first, then the role.
                        summary(role) {
                            const keys = Object.keys(this.now);
                            const can = keys.filter((p) => {
                                const v = norm(p, this.now[p]);
                                if (v === 'allow') return true;
                                if (v === 'remove') return false;
                                return (o.defaults[role] || []).indexOf(p) >= 0;
                            });
                            return 'can do ' + can.length + ' of ' + keys.length + ' — '
                                + (can.length ? can.map((p) => o.labels[p]).join(', ') : 'nothing on this list') + '.';
                        },
                    };
                }
            </script>
            @endonce
