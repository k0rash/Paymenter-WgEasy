<div class="container">

    <!-- "Title" -->
    <h2 class="text-xl font-bold mb-4">VPN - {{ $clientName }}</h2>

    <!-- Button Action -->
    <div class="mb-3 flex flex-wrap gap-2">
        <a href="{{ route('servers.wgeasy.download', ['service' => $service->id]) }}" class="flex items-center gap-2 justify-center bg-primary text-white text-sm font-semibold hover:bg-primary/80 py-2.5 lg:py-2 px-4.5 rounded-md duration-300 cursor-pointer h-fit w-fit">Download VPN</a>
        <button id="btnQr" class="flex items-center gap-2 justify-center bg-primary text-white text-sm font-semibold hover:bg-primary/80 py-2.5 lg:py-2 px-4.5 rounded-md duration-300 cursor-pointer disabled:cursor-not-allowed disabled:opacity-50 h-fit w-fit">Show QR Code</button>
        <button id="btnToggle" class="flex items-center gap-2 justify-center bg-primary text-white text-sm font-semibold hover:bg-primary/80 py-2.5 lg:py-2 px-4.5 rounded-md duration-300 cursor-pointer disabled:cursor-not-allowed disabled:opacity-50 h-fit w-fit">{{ $vpnEnabled ? 'Disable VPN' : 'Enable VPN' }}</button>
        <button id="btnRecreate" class="flex items-center gap-2 justify-center bg-red-700 text-white text-sm font-semibold hover:bg-red-600 py-2.5 lg:py-2 px-4.5 rounded-md duration-300 cursor-pointer disabled:cursor-not-allowed disabled:opacity-50 h-fit w-fit">Recreate VPN</button>
    </div>

    <!-- Modal QR Code -->
    <div id="qrModal" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50" onclick="if(event.target === this) this.classList.add('hidden')">
        <div class="bg-background-secondary rounded-lg p-6 max-w-md w-full mx-4 relative">
            <button onclick="document.getElementById('qrModal').classList.add('hidden')" class="absolute top-2 right-2 text-gray-500 text-2xl font-bold">&times;</button>
            <h2 class="text-xl font-bold mb-4 ">QR Code - {{ $clientName }}</h2>
            <div class="flex justify-center">
                <img id="qrImage" src="" alt="QR Code" class="max-w-full h-auto">
            </div>
        </div>
    </div>

    <!-- Bandwidth Stats -->
    <div class="bg-background-secondary rounded-lg shadow-lg p-6 mt-6">
        <h2 class="text-xl font-bold mb-4">Bandwidth Usage</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
            <div class="bg-gradient-to-br from-blue-500 to-blue-600 rounded-lg p-4 shadow-md">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium">Total Download</p>
                        <p id="totalDownload" class="text-2xl font-bold mt-1">0 MB</p>
                    </div>
                    <div class="bg-opacity-20 rounded-full p-3">
                        <svg class="w-8 h-8" fill="none" stroke="#3b82f6" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M9 19l3 3m0 0l3-3m-3 3V10"/>
                        </svg>
                    </div>
                </div>
            </div>
            
            <div class="bg-gradient-to-br from-green-500 to-green-600 rounded-lg p-4 shadow-md">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium">Total Upload</p>
                        <p id="totalUpload" class="text-2xl font-bold mt-1">0 MB</p>
                    </div>
                    <div class="bg-opacity-20 rounded-full p-3">
                        <svg class="w-8 h-8" fill="none" stroke="#10b981" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"/>
                        </svg>
                    </div>
                </div>
            </div>
        </div>
        <canvas id="vpnChart" height="100"></canvas>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
const serviceId = {{ $service->id }};
let vpnEnabled = {{ $vpnEnabled ? 'true' : 'false' }};

const api = {
    call: async (endpoint, method = 'GET') => {
        const res = await fetch(`/api/wgeasy/${serviceId}/${endpoint}`, { method });
        return res.json();
    },
    handleResponse: (data) => {
        if (data.error) alert(data.error);
        else if (data.message); //alert(data.message);
        return !data.error;
    }
};

// QR Code toggle
document.getElementById('btnQr').addEventListener('click', async () => {
    const modal = document.getElementById('qrModal');
    const img = document.getElementById('qrImage');
    
    try {
        img.src = `/api/wgeasy/${serviceId}/qrcode?t=${Date.now()}`;
        img.onerror = () => alert('Failed to load QR code');
        modal.classList.remove('hidden');
        modal.classList.add('flex');
    } catch (err) {
        alert('Error loading QR code: ' + err.message);
    }
});

// Toggle VPN
document.getElementById('btnToggle').addEventListener('click', async () => {
    const endpoint = vpnEnabled ? 'suspend' : 'unsuspend';
    const data = await api.call(endpoint, 'POST');
    
    if (api.handleResponse(data)) {
        vpnEnabled = !vpnEnabled;
        document.getElementById('btnToggle').innerText = vpnEnabled ? 'Disable VPN' : 'Enable VPN';
    }
});

// Recreate VPN
document.getElementById('btnRecreate').addEventListener('click', async () => {
    api.handleResponse(await api.call('recreate', 'POST'));
});

// Chart setup
const ctx = document.getElementById('vpnChart').getContext('2d');

// Gradient Download (bleu)
const gradientDownload = ctx.createLinearGradient(0, 0, 0, 400);
gradientDownload.addColorStop(0, 'rgba(59, 130, 246, 0.4)');
gradientDownload.addColorStop(1, 'rgba(59, 130, 246, 0)');

// Gradient Upload (vert)
const gradientUpload = ctx.createLinearGradient(0, 0, 0, 400);
gradientUpload.addColorStop(0, 'rgba(16, 185, 129, 0.4)');
gradientUpload.addColorStop(1, 'rgba(16, 185, 129, 0)');

const vpnChart = new Chart(ctx, {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            { 
                label: 'Download (MB/5s)', 
                data: [], 
                borderColor: '#3b82f6',
                backgroundColor: gradientDownload,
                fill: true,
                tension: 0.4,
                borderWidth: 3,
                pointRadius: 0,
                pointHoverRadius: 6,
                pointBackgroundColor: '#3b82f6',
                pointBorderColor: '#fff',
                pointBorderWidth: 2
            },
            { 
                label: 'Upload (MB/5s)', 
                data: [], 
                borderColor: '#10b981',
                backgroundColor: gradientUpload,
                fill: true,
                tension: 0.4,
                borderWidth: 3,
                pointRadius: 0,
                pointHoverRadius: 6,
                pointBackgroundColor: '#10b981',
                pointBorderColor: '#fff',
                pointBorderWidth: 2
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: true,
        interaction: {
            mode: 'index',
            intersect: false,
        },
        plugins: { 
            legend: { 
                position: 'top',
                labels: {
                    usePointStyle: true,
                    padding: 15,
                    font: {
                        size: 13,
                        weight: '600'
                    }
                }
            },
            tooltip: {
                backgroundColor: 'rgba(0, 0, 0, 0.8)',
                padding: 12,
                titleFont: {
                    size: 14,
                    weight: 'bold'
                },
                bodyFont: {
                    size: 13
                },
                borderColor: 'rgba(255, 255, 255, 0.2)',
                borderWidth: 1
            }
        },
        scales: { 
            y: { 
                beginAtZero: true,
                grid: {
                    display: false
                },
                border: {
                    display: false
                },
                ticks: {
                    font: {
                        size: 12
                    },
                    padding: 8
                }
            },
            x: {
                grid: {
                    display: false
                },
                border: {
                    display: false
                },
                ticks: {
                    font: {
                        size: 11
                    },
                    maxRotation: 0,
                    autoSkip: true,
                    maxTicksLimit: 10
                }
            }
        }
    }
});

// Update stats
let lastDownload = 0;
let lastUpload = 0;

function formatBytes(bytes) {
    if (bytes === 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
}

async function updateVpnStats() {
    try {
        const res = await fetch(`/api/wgeasy/${serviceId}/stats`);
        const data = await res.json();
        if (data.error) {
            console.error('Stats error:', data.error);
            return;
        }

       // console.log('Stats received:', data);

        const totalUpload = data.download || 0;
        const totalDownload = data.upload || 0;

        document.getElementById('totalDownload').textContent = formatBytes(totalDownload);
        document.getElementById('totalUpload').textContent = formatBytes(totalUpload);

        const downloadDiff = Math.max(0, totalDownload - lastDownload);
        const uploadDiff = Math.max(0, totalUpload - lastUpload);
        
        const downloadSpeed = parseFloat((downloadDiff / 1048576).toFixed(2));
        const uploadSpeed = parseFloat((uploadDiff / 1048576).toFixed(2));

       // console.log('Speed - Download:', downloadSpeed, 'MB/5s, Upload:', uploadSpeed, 'MB/5s');

        lastDownload = totalDownload;
        lastUpload = totalUpload;

        const time = new Date().toLocaleTimeString('us-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        vpnChart.data.labels.push(time);
        vpnChart.data.datasets[0].data.push(downloadSpeed);
        vpnChart.data.datasets[1].data.push(uploadSpeed);

        if (vpnChart.data.labels.length > 20) {
            vpnChart.data.labels.shift();
            vpnChart.data.datasets.forEach(ds => ds.data.shift());
        }

        vpnChart.update('none');
    } catch (err) {
        console.error('Stats error:', err);
    }
}

updateVpnStats();
//setInterval(updateVpnStats, 5000);
</script>