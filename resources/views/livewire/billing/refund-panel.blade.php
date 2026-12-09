@use('App\Enums\PaymentMethod')
@use('App\Enums\RefundStatus')

@php
    $m = fn (int $kobo) => ($kobo < 0 ? '-' : '') . $symbol . number_format(abs($kobo) / 100, 2);
@endphp

<div>
    @if ($rows->isNotEmpty() || $requests->isNotEmpty())
        <div class="bg-white p-4 shadow sm:rounded-lg">
            <h3 class="font-semibold text-gray-800">Refunds</h3>
            <p class="mt-1 text-xs text-gray-500">
                Staff ask for a refund and a manager approves it. Nothing changes on the bill until it is approved.
            </p>

            @if ($notice !== '')
                <div class="mt-3 rounded-md bg-green-50 p-2 text-sm text-green-800">{{ $notice }}</div>
            @endif
            @if ($error !== '')
                <div class="mt-3 rounded-md bg-red-50 p-2 text-sm text-red-800">{{ $error }}</div>
            @endif

            {{-- Cancelled booking: what the terms allow --}}
            @if ($suggestion)
                <div class="mt-3 rounded-md bg-blue-50 p-3 text-sm text-blue-900">
                    <p>{{ $suggestion['reason'] }}</p>

                    @if ($suggestion['amount'] > 0)
                        <p class="mt-1">The terms allow <span class="font-semibold">{{ $m($suggestion['amount']) }}</span> back.</p>

                        @if ($canPost)
                            <button type="button" wire:click="requestSuggested" wire:loading.attr="disabled" wire:target="requestSuggested"
                                    class="mt-2 rounded-md bg-blue-700 px-3 py-1.5 text-sm font-semibold text-white hover:bg-blue-600">Request this refund</button>
                        @endif
                    @else
                        <p class="mt-1 text-xs text-blue-800">A refund can still be requested below. A manager decides.</p>
                    @endif
                </div>
            @endif

            {{-- Ask for a refund --}}
            @if ($panel === 'request' && $canPost && $target)
                <div class="mt-4 rounded-md bg-gray-50 p-3">
                    <p class="mb-3 text-sm font-medium text-gray-900">
                        Refund from the {{ $target->method->label() }} payment of {{ $m($target->amount) }}
                        on {{ $target->paid_at->format('d M Y') }}
                    </p>

                    <div class="grid gap-3 sm:grid-cols-3">
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Amount ({{ $symbol }})</label>
                            <input type="number" step="0.01" min="0" wire:model="amount" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                            @error('amount') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Pay out by</label>
                            <select wire:model="method" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                @foreach ($methods as $option)
                                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                @endforeach
                            </select>
                            @error('method') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Reason</label>
                            <input type="text" wire:model="reason" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                            @error('reason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="mt-3 flex gap-2">
                        <button type="button" wire:click="submitRequest" wire:loading.attr="disabled" wire:target="submitRequest"
                                class="rounded-md bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">Request refund</button>
                        <button type="button" wire:click="closePanel"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close</button>
                    </div>
                </div>
            @endif

            {{-- Approve --}}
            @if ($panel === 'approve' && $canAdjust && $decisionRequest)
                <div class="mt-4 rounded-md bg-green-50 p-3">
                    <p class="text-sm font-medium text-green-900">
                        Approve a refund of {{ $m($decisionRequest->amount) }} by {{ $decisionRequest->method->label() }}
                    </p>
                    <p class="mt-1 text-xs text-green-800">
                        It will be recorded on the bill as a negative payment. Reason given: {{ $decisionRequest->reason }}
                    </p>

                    <label class="mt-3 block text-sm font-medium text-gray-700">Note (optional)</label>
                    <input type="text" wire:model="note" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('note') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

                    <div class="mt-3 flex gap-2">
                        <button type="button" wire:click="submitApprove" wire:loading.attr="disabled" wire:target="submitApprove"
                                class="rounded-md bg-green-700 px-3 py-2 text-sm font-semibold text-white hover:bg-green-600">Approve</button>
                        <button type="button" wire:click="closePanel"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Cancel</button>
                    </div>
                </div>
            @endif

            {{-- Reject --}}
            @if ($panel === 'reject' && $canAdjust && $decisionRequest)
                <div class="mt-4 rounded-md bg-red-50 p-3">
                    <p class="text-sm font-medium text-red-900">
                        Reject the refund of {{ $m($decisionRequest->amount) }}
                    </p>

                    <label class="mt-3 block text-sm font-medium text-gray-700">Why (required)</label>
                    <input type="text" wire:model="note" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('note') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

                    <div class="mt-3 flex gap-2">
                        <button type="button" wire:click="submitReject" wire:loading.attr="disabled" wire:target="submitReject"
                                class="rounded-md bg-red-700 px-3 py-2 text-sm font-semibold text-white hover:bg-red-600">Reject</button>
                        <button type="button" wire:click="closePanel"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Cancel</button>
                    </div>
                </div>
            @endif

            {{-- Payments that can be refunded --}}
            @if ($rows->isNotEmpty())
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="text-left text-xs font-semibold uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-4">Paid</th>
                                <th class="py-2 pr-4">Payment</th>
                                <th class="py-2 pr-4 text-right">Amount</th>
                                <th class="py-2 pr-4 text-right">Can still be refunded</th>
                                <th class="py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($rows as $row)
                                @php $p = $row['payment']; @endphp
                                <tr wire:key="refundable-{{ $p->id }}">
                                    <td class="whitespace-nowrap py-2 pr-4">{{ $p->paid_at->format('d M Y H:i') }}</td>
                                    <td class="py-2 pr-4">
                                        {{ $p->type->label() }} by {{ $p->method->label() }}
                                        @if ($p->reference)
                                            <span class="text-xs text-gray-500">({{ $p->reference }})</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap py-2 pr-4 text-right">{{ $m($p->amount) }}</td>
                                    <td class="whitespace-nowrap py-2 pr-4 text-right">{{ $m($row['refundable']) }}</td>
                                    <td class="whitespace-nowrap py-2 text-right">
                                        @if ($p->method === PaymentMethod::Gateway)
                                            <span class="text-xs text-gray-500">Refunded through the gateway</span>
                                        @elseif ($canPost)
                                            <button type="button" wire:click="openRequest({{ $p->id }})" class="text-xs text-indigo-600 hover:underline">Refund</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            {{-- Requests --}}
            @if ($requests->isNotEmpty())
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="text-left text-xs font-semibold uppercase text-gray-500">
                            <tr>
                                <th class="py-2 pr-4">Asked</th>
                                <th class="py-2 pr-4">Refund requests</th>
                                <th class="py-2 pr-4 text-right">Amount</th>
                                <th class="py-2 pr-4">Status</th>
                                <th class="py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($requests as $r)
                                @php
                                    $pending = $r->status === RefundStatus::Pending;
                                    $mine = $r->requested_by === $userId;
                                @endphp
                                <tr wire:key="request-{{ $r->id }}">
                                    <td class="whitespace-nowrap py-2 pr-4">
                                        {{ $r->created_at->format('d M Y H:i') }}
                                        <p class="text-xs text-gray-500">{{ $r->requester?->name }}</p>
                                    </td>
                                    <td class="py-2 pr-4">
                                        {{ $r->reason }}
                                        <p class="text-xs text-gray-500">Pay out by {{ $r->method->label() }}</p>
                                        @if (! $pending && $r->decided_at)
                                            <p class="text-xs text-gray-500">
                                                {{ $r->status->label() }} by {{ $r->decider?->name }} on {{ $r->decided_at->format('d M Y H:i') }}@if ($r->decision_note): {{ $r->decision_note }}@endif
                                            </p>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap py-2 pr-4 text-right">{{ $m($r->amount) }}</td>
                                    <td class="py-2 pr-4">
                                        <span class="rounded-full px-2 py-0.5 text-xs {{ $r->status->badgeClasses() }}">{{ $r->status->label() }}</span>
                                    </td>
                                    <td class="space-x-3 whitespace-nowrap py-2 text-right">
                                        @if ($pending)
                                            @if ($canAdjust && (! $mine || $isOwner))
                                                <button type="button" wire:click="openApprove({{ $r->id }})" class="text-xs font-semibold text-green-700 hover:underline">Approve</button>
                                                <button type="button" wire:click="openReject({{ $r->id }})" class="text-xs text-red-600 hover:underline">Reject</button>
                                            @elseif ($canAdjust && $mine)
                                                <span class="text-xs text-gray-500">Another manager must approve</span>
                                            @endif

                                            @if ($canPost && ($mine || $canAdjust))
                                                <button type="button" wire:click="withdraw({{ $r->id }})" wire:confirm="Withdraw this refund request?" class="text-xs text-gray-600 hover:underline">Withdraw</button>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif
</div>