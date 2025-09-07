<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center mb-4">
            <h1 class="font-semibold text-xl light:text-gray-800 leading-tight">Bulk Email Validator</h1>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            {{-- Flash Messages --}}
            @if (session('success'))
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
                    {{ session('success') }}
                </div>
            @endif
            @if (session('error'))
                <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                    {{ session('error') }}
                </div>
            @endif

            {{-- Upload Form Card --}}
            <div class="dark:bg-gray-700 bg-gray-200 rounded-lg shadow-md mb-6 p-6">
                <h2 class="text-lg font-semibold mb-4">Upload Emails</h2>
                <form action="{{ route('emails.upload') }}" method="POST" enctype="multipart/form-data"
                    class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-sm font-medium dark:text-gray-300">Upload CSV (one email per
                            row)</label>
                        <input type="file" name="file" accept=".csv,.txt"
                            class="mt-1 block w-full border p-2 rounded" required>
                    </div>
                    <div class="flex space-x-4">
                        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded hover:bg-blue-700">
                            Upload & Queue
                        </button>
                        @if ($currentBatchId)
                            <a href="{{ route('emails.export', ['batch_id' => $currentBatchId]) }}"
                                class="px-3 py-3 border light:border-transparent dark:border-white-600 dark:bg-gray-800 
              dark:text-white text-sm leading-4 font-medium rounded-md text-gray-500 bg-white 
              light:hover:text-gray-700 dark:hover:text-gray-300">
                                Export Results
                            </a>
                        @endif
                        {{-- <a href="{{ route('emails.export') }}"
                            class="bg-gray-600 text-white px-4 py-2 rounded hover:bg-gray-700">
                            Export Results
                        </a> --}}
                    </div>
                </form>
            </div>

            {{-- Status Summary Card --}}
            <div class="dark:bg-gray-700 bg-gray-200 rounded-lg shadow-md mb-6 p-6">
                <div class="p-6">
                    <h2 class="text-lg font-semibold mb-4">Status Summary</h2>
                    <div class="grid grid-cols-5 gap-4">
                        <div class="p-4 bg-blue-100 rounded-lg">
                            <div class="text-sm text-blue-800">Pending</div>
                            <div class="text-2xl font-bold text-blue-800" id="pending-count">0</div>
                        </div>
                        <div class="p-4 bg-green-100 rounded-lg">
                            <div class="text-sm text-green-800">Valid</div>
                            <div class="text-2xl font-bold text-green-800" id="valid-count">0</div>
                        </div>
                        <div class="p-4 bg-red-100 rounded-lg">
                            <div class="text-sm text-red-800">Invalid</div>
                            <div class="text-2xl font-bold text-red-800" id="invalid-count">0</div>
                        </div>
                        <div class="p-4 bg-yellow-100 rounded-lg">
                            <div class="text-sm text-yellow-800">Catch-all</div>
                            <div class="text-2xl font-bold text-yellow-800" id="catch-all-count">0</div>
                        </div>
                        <div class="p-4 bg-gray-100 rounded-lg">
                            <div class="text-sm text-gray-800">Unknown</div>
                            <div class="text-2xl font-bold text-gray-800" id="unknown-count">0</div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Emails Table Card --}}
            @if ($currentBatchId && $emails && $emails->count() > 0)
                <div class="dark:bg-gray-700 bg-gray-200 rounded-lg shadow-md mb-6 p-6">
                    <div class="flex justify-between items-center mb-4">
                        <h2 class="text-lg font-semibold">Emails</h2>
                        @if ($currentBatchId)
                            <form action="{{ route('emails.clear', ['batch_id' => $currentBatchId]) }}" method="POST"
                                class="inline"
                                onsubmit="return confirm('Are you sure? This will delete all emails in this batch.')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="bg-red-600 text-white px-4 py-2 rounded hover:bg-red-700">
                                    Clear Batch Emails
                                </button>
                            </form>
                        @endif
                    </div>

                    <div class="overflow-x-auto">
                        <table class="min-w-full dark:bg-gray-700 bg-gray-200 divide-y divide-gray-200">
                            <thead class="bg-gray-200">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">#</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Email
                                    </th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Status
                                    </th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase is-disposable">
                                        Disposable
                                    </th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Reason
                                    </th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Queued
                                        At
                                    </th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Batch
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="dark:bg-gray-700 bg-gray-200 divide-y divide-gray-200">
                                @foreach ($emails as $e)
                                    <tr id="email-row-{{ $e->id }}">
                                        <td class="px-6 py-4">{{ $e->id }}</td>
                                        <td class="px-6 py-4">{{ $e->email }}</td>
                                        <td class="px-6 py-4 status">{{ $e->status }}</td>
                                        <td class="px-6 py-4">{{ $e->is_disposable ? 'Yes' : 'No' }}</td>
                                        <td class="px-6 py-4 reason">{{ $e->reason ?? '-' }}</td>
                                        <td class="px-6 py-4">{{ $e->created_at->diffForHumans() }}</td>
                                        <td class="px-6 py-4">{{ $e->batch?->id ?? '-' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-4">
                        {{ $emails->links() }}
                    </div>

                    <div class="flex justify-between mt-6">
                        <div class="flex space-x-4">
                            <form action="{{ route('emails.saveBatch', $emails->first()?->batch_id ?? 0) }}"
                                method="POST">
                                @csrf
                                <button type="submit"
                                    class="bg-yellow-500 text-white px-4 py-2 rounded hover:bg-yellow-600">
                                    Save & Pause Current Batch
                                </button>
                            </form>
                            <form action="{{ route('emails.resumeBatch', $emails->first()?->batch_id ?? 0) }}"
                                method="POST">
                                @csrf
                                <button type="submit"
                                    class="bg-green-600 text-white px-4 py-2 rounded hover:bg-green-700">
                                    Resume Batch
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Saved Batches Card --}}
            <div class="dark:bg-gray-700 bg-gray-200 rounded-lg shadow-md p-6">
                <div class="flex justify-between items-center mb-4">
                    <h2 class="text-lg font-semibold mb-4">Saved Batches</h2>
                    {{-- <form action="{{ route('emails.deleteBatchTwo', $batch->id) }}" method="POST" class="inline"
                        onsubmit="return confirm('Are you sure you want to delete this batch and all its emails?')">
                        @csrf
                        @method('DELETE')
                        <button class="bg-red-600 text-white px-3 py-1 rounded hover:bg-red-700">
                            Delete Entire Batch
                        </button>
                    </form> --}}
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full dark:bg-gray-700 bg-gray-200 divide-y divide-gray-700">
                        <thead class="bg-gray-200">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Batch ID
                                </th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Name</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody class="dark:bg-gray-700 bg-gray-200 divide-y divide-gray-200">
                            @foreach ($batches as $batch)
                                <tr class="{{ $currentBatchId == $batch->id ? 'dark:bg-gray-700 bg-gray-200' : '' }}">
                                    <td class="px-6 py-4">{{ $batch->id }}</td>
                                    <td class="px-6 py-4">{{ $batch->name }}</td>
                                    <td class="px-6 py-4">{{ ucfirst($batch->status) }}</td>
                                    <td class="px-6 py-4">
                                        <div class="flex space-x-2">
                                            <a href="{{ route('emails.index', ['batch_id' => $batch->id]) }}"
                                                class="{{ $currentBatchId == $batch->id ? 'bg-blue-700' : 'bg-blue-300' }} text-white px-3 py-1 rounded hover:bg-blue-600">
                                                {{ $currentBatchId == $batch->id ? 'Viewing' : 'View' }}
                                            </a>
                                            @if ($batch->status === 'running')
                                                <form action="{{ route('emails.saveBatch', $batch->id) }}"
                                                    method="POST" class="inline">
                                                    @csrf
                                                    <button
                                                        class="bg-yellow-500 text-white px-3 py-1 rounded hover:bg-yellow-600">
                                                        Save & Pause
                                                    </button>
                                                </form>
                                            @else
                                                <form action="{{ route('emails.resumeBatch', $batch->id) }}"
                                                    method="POST" class="inline">
                                                    @csrf
                                                    <button
                                                        class="bg-green-600 text-white px-3 py-1 rounded hover:bg-green-700">
                                                        Resume
                                                    </button>
                                                </form>
                                            @endif
                                            <form action="{{ route('emails.deleteBatch', $batch->id) }}"
                                                method="POST" class="inline"
                                                onsubmit="return confirm('Are you sure you want to delete this batch? This will delete all associated emails.')">
                                                @csrf
                                                @method('DELETE')
                                                <button
                                                    class="bg-red-600 text-white px-3 py-1 rounded hover:bg-red-700">
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                const updateSummary = async () => {
                    try {
                        const urlParams = new URLSearchParams(window.location.search);
                        const batchId = urlParams.get('batch_id');
                        const url = "{{ route('emails.statuses') }}" + (batchId ? `?batch_id=${batchId}` : '');
                        const res = await fetch(url);
                        if (!res.ok) throw new Error('Network error');
                        const data = await res.json();

                        // Update summary counts
                        const mapping = {
                            pending: 'pending-count',
                            valid: 'valid-count',
                            invalid: 'invalid-count',
                            'catch-all': 'catch-all-count',
                            unknown: 'unknown-count'
                        };

                        data.forEach(item => {
                            const elId = mapping[item.status];
                            if (elId) {
                                document.getElementById(elId).textContent = item.total;
                            }
                        });

                        // If there are any pending emails, refresh the whole page after 5 seconds
                        if (data.some(item => item.status === 'pending')) {
                            setTimeout(() => window.location.reload(), 10000);
                        }
                    } catch (e) {
                        console.error('Error updating status:', e);
                    }
                };

                // Function to update email row
                const updateEmailRow = (email) => {
                    const row = document.getElementById(`email-row-${email.id}`);
                    if (!row) {
                        // If row doesn't exist, create it
                        const tbody = document.querySelector('tbody');
                        const newRow = document.createElement('tr');
                        newRow.id = `email-row-${email.id}`;
                        newRow.innerHTML = `
                    <td class="px-6 py-4">${email.id}</td>
                    <td class="px-6 py-4">${email.email}</td>
                    <td class="px-6 py-4 status">${email.status}</td>
                    <td class="px-6 py-4 is-disposable">${email.is_disposable ? 'Yes' : 'No'}</td>
                    <td class="px-6 py-4 reason">${email.reason || '-'}</td>
                    <td class="px-6 py-4">${email.created_at_diff}</td>
                    <td class="px-6 py-4">${email.batch_id || '-'}</td>
                `;
                        tbody.insertBefore(newRow, tbody.firstChild);
                    } else {
                        // Update existing row
                        const cells = {
                            'status': email.status,
                            'is_disposable': email.is_disposable ? 'Yes' : 'No',
                            'reason': email.reason || '-'
                        };

                        row.querySelector('.status').textContent = cells.status;
                        row.querySelector('.is-disposable').textContent = cells.is_disposable;
                        row.querySelector('.reason').textContent = cells.reason;

                        // Add appropriate status-based styling
                        row.className = ''; // Clear existing classes
                        row.classList.add('status-' + email.status.toLowerCase());
                    }
                };

                // Initial + periodic updates
                updateSummary();
                const interval = setInterval(updateSummary, 3000);
                window.addEventListener('beforeunload', () => clearInterval(interval));

                // Listen for real-time updates
                window.Echo.channel('emails')
                    .listen('EmailUpdated', (e) => {
                        const urlParams = new URLSearchParams(window.location.search);
                        const currentBatchId = urlParams.get('batch_id');

                        if (!currentBatchId || e.email.batch_id === parseInt(currentBatchId)) {
                            updateSummary();
                            updateEmailRow(e.email);
                        }
                    });

                // Add CSS for status-based styling
                const style = document.createElement('style');
                style.textContent = `
            .status-pending { background-color: rgba(59, 130, 246, 0.1); }
            .status-valid { background-color: rgba(16, 185, 129, 0.1); }
            .status-invalid { background-color: rgba(239, 68, 68, 0.1); }
            .status-catch_all { background-color: rgba(245, 158, 11, 0.1); }
            .status-unknown { background-color: rgba(107, 114, 128, 0.1); }
        `;
                document.head.appendChild(style);
            });
        </script>
    @endpush
</x-app-layout>
