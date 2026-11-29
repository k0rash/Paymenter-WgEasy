<?php

namespace Paymenter\Extensions\Servers\Wgeasy;

use App\Classes\Extension\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Route;

class Wgeasy extends Server
{
    public function boot()
    {
        require __DIR__ . '/routes.php';
        View::addNamespace('servers.wgeasy', __DIR__ . '/resources/views');

        $routes = [
            ['get', '/servers/wgeasy/{service}/download', 'downloadConfiguration', 'servers.wgeasy.download'],
            ['get', '/api/wgeasy/{service}/qrcode', 'getQrCode'],
            ['post', '/api/wgeasy/{service}/suspend', 'apiSuspend'],
            ['post', '/api/wgeasy/{service}/unsuspend', 'apiUnsuspend'],
            ['post', '/api/wgeasy/{service}/recreate', 'apiRecreate'],
            ['get', '/api/wgeasy/{service}/stats', 'getStats'],
        ];

        foreach ($routes as $route) {
            [$method, $uri, $action, $name] = array_pad($route, 4, null);
            $r = Route::$method($uri, [self::class, $action])->where('service', '[0-9]+');
            if ($name) $r->name($name);
        }
    }


    private function webhookLog(string $title, string $message, string $color = 'grey', array $fields = []): void
    {
        $active = $this->config('wh_av');
        if (!$active) return;
 
        $url = $this->config('wh_logs');
        if (empty($url)) return;
 
        $colors = [
            'green'  => 0x2ecc71,
            'orange' => 0xe67e22,
            'red'    => 0xe74c3c,
            'blue'   => 0x3498db,
            'grey'   => 0x95a5a6,
        ];
 
        $embed = [
            'title'       => $title,
            'description' => $message,
            'color'       => $colors[$color] ?? $colors['grey'],
            'timestamp'   => now()->toIso8601String(),
            'footer'      => ['text' => 'WG-Easy · Paymenter'],
        ];
 
        if (!empty($fields)) {
            $embed['fields'] = array_map(fn($f) => [
                'name'   => $f['name']   ?? '',
                'value'  => $f['value']  ?? '',
                'inline' => $f['inline'] ?? true,
            ], $fields);
        }
 
        try {
            Http::timeout(5)->post($url, [
                'embeds' => [$embed],
            ]);
        } catch (\Throwable $e) {
            \Log::warning('error -> ' . $e->getMessage());
        }
    }
    

    protected function makeRequest(string $endpoint, string $method = 'GET', array $data = [], bool $raw = false)
    {  // fix v15.1.0
        $host = rtrim($this->config('wg_host'), '/');
        $username = $this->config('wg_username');
        $password = $this->config('wg_password');

        $client = Http::acceptJson()
            ->withOptions(['verify' => false])
            ->withBasicAuth($username, $password);

        $response = match (strtoupper($method)) {
            'GET' => $client->get("{$host}{$endpoint}", $data),
            'POST' => $client->asJson()->post("{$host}{$endpoint}", $data),
            'DELETE' => $client->delete("{$host}{$endpoint}"),
            default => throw new \InvalidArgumentException("Unsupported method: $method"),
        };

        if (!$response->successful()) {
            throw new \Exception("HTTP {$response->status()} - " . $response->body());
        }
        
        return $raw ? $response->body() : ($response->json() ?? []);
    }

    protected function request(string $endpoint, string $method = 'GET', array $data = []): array
    {
        return $this->makeRequest($endpoint, $method, $data, false);
    }

    protected function requestRaw(string $endpoint, string $method = 'GET', array $data = [])
    {
        return $this->makeRequest($endpoint, $method, $data, true);
    }


    public function getConfig($values = []): array
    {
        return [
            ['name' => 'wg_host', 'type' => 'text', 'label' => 'wg-easy URL', 'required' => true],
            ['name' => 'wg_username', 'type' => 'text', 'label' => 'wg-easy Admin Username', 'required' => true],
            ['name' => 'wg_password', 'type' => 'password', 'label' => 'wg-easy Admin Password', 'required' => true],
            ['name' => 'wh_logs', 'type' => 'password', 'label' => 'wg-easy discord webhook logs', 'required' => false],
            ['name' => 'wh_av', 'type' => 'checkbox', 'label' => 'Activate wg-easy logs', 'required' => false],
        ];
    }


    public function getProductConfig($values = []): array
    {
        return [
            ['name' => 'client_prefix', 'type' => 'text', 'label' => 'Client Name Prefix', 'default' => 'wg', 'required' => true],
        ];
    }


    private function getClientName(Service $service): ?string
    {
        return $service->properties()->where('key', 'client_name')->first()?->value;
    }

    private function findClient(string $clientName): ?array
    {
        $clients = $this->request('/api/client', 'GET');
        return collect($clients)->firstWhere('name', $clientName);
    }


    public function createServer(Service $service, $settings, $properties)
    { // fix v15.1.0
        $clientName = ($settings['client_prefix'] ?? 'wg') . $service->id;
        try {
            $existingClient = $this->findClient($clientName);
            if ($existingClient) {
                throw new \Exception("Client {$clientName} already exists");
            }
            $response = $this->request('/api/client', 'POST', [
                'name' => $clientName,
                'expiresAt' => null
            ]);

            $service->properties()->updateOrCreate(['key' => 'client_name'], ['value' => $clientName]);

            $this->webhookLog(
                '✅ VPN Created',
                "A new VPN client has been created successfully.",
                'green',
                [
                    ['name' => 'Client',     'value' => $clientName],
                    ['name' => 'Service ID', 'value' => (string) $service->id],
                ]
            );
            
            return "✅ VPN client created: {$clientName}";
        } catch (\Exception $e) {

            $this->webhookLog(
                '❌ VPN Creation Failed',
                "Failed to create VPN client.",
                'red',
                [
                    ['name' => 'Client',     'value' => $clientName],
                    ['name' => 'Service ID', 'value' => (string) $service->id],
                    ['name' => 'Error',      'value' => $e->getMessage(), 'inline' => false],
                ]
            );

            return "❌ Error creating VPN: " . $e->getMessage();
        }
    }


    public function suspendServer(Service $service, $settings, $properties)
    {
        $clientName = $service->properties()->where('key', 'client_name')->first()?->value;
        if (!$clientName) {
            $this->webhookLog('⚠️ Suspend Failed', 'Client name not found in database.', 'orange', [
                ['name' => 'Service ID', 'value' => (string) $service->id],
            ]);
            return '⚠️ Client name not found.';
        }


        try {
            $clients = $this->request('/api/client', 'GET');
            $client = collect($clients)->firstWhere('name', $clientName);
            if (!$client) throw new \Exception("Client not found");

            $this->request("/api/client/{$client['id']}/disable", 'POST');

            $service->status = 'suspended';
            $service->save();

            $this->webhookLog(
                '🟠 VPN Suspended',
                "VPN client has been suspended.",
                'orange',
                [
                    ['name' => 'Client',     'value' => $clientName],
                    ['name' => 'Service ID', 'value' => (string) $service->id],
                ]
            );

            return "🟠 VPN suspended: {$clientName}";
        } catch (\Exception $e) {

            $this->webhookLog(
                '❌ Suspend Failed',
                "An error occurred while suspending the VPN.",
                'red',
                [
                    ['name' => 'Client',     'value' => $clientName],
                    ['name' => 'Service ID', 'value' => (string) $service->id],
                    ['name' => 'Error',      'value' => $e->getMessage(), 'inline' => false],
                ]
            );

            return "❌ Error suspending VPN: " . $e->getMessage();
        }
    }


    public function unsuspendServer(Service $service, $settings, $properties)
    {
        $clientName = $service->properties()->where('key', 'client_name')->first()?->value;
        if (!$clientName) {
            $this->webhookLog('⚠️ Unsuspend Failed', 'Client name not found in database.', 'orange', [
                ['name' => 'Service ID', 'value' => (string) $service->id],
            ]);
            return '⚠️ Client name not found.';
        }

        try {
            $clients = $this->request('/api/client', 'GET');
            $client = collect($clients)->firstWhere('name', $clientName);
            if (!$client) throw new \Exception("Client not found");

            $this->request("/api/client/{$client['id']}/enable", 'POST');

            $service->status = 'active';
            $service->save();

            $this->webhookLog(
                '🔵 VPN Unsuspended',
                "VPN client has been re-enabled.",
                'blue',
                [
                    ['name' => 'Client',     'value' => $clientName],
                    ['name' => 'Service ID', 'value' => (string) $service->id],
                ]
            );

            return "🔵 VPN unsuspended (enabled): {$clientName}";
        } catch (\Exception $e) {

            $this->webhookLog(
                '❌ Unsuspend Failed',
                "An error occurred while enabling the VPN.",
                'red',
                [
                    ['name' => 'Client',     'value' => $clientName],
                    ['name' => 'Service ID', 'value' => (string) $service->id],
                    ['name' => 'Error',      'value' => $e->getMessage(), 'inline' => false],
                ]
            );

            return "Error enabling VPN: " . $e->getMessage();
        }
    }


    public function terminateServer(Service $service, $settings, $properties)
    {

        $clientName = $properties['client_name']
            ?? $service->properties()->where('key', 'client_name')->first()?->value;

        if (!$clientName) {
            $this->webhookLog('⚠️ Terminate Failed', 'Client name not found in database.', 'orange', [
                ['name' => 'Service ID', 'value' => (string) $service->id],
            ]);
            return 'Client name not found.';
        }

        try {
            $clients = $this->request('/api/client', 'GET');
            $client = collect($clients)->firstWhere('name', $clientName);

            if ($client) {
                $this->request("/api/client/{$client['id']}", 'DELETE');
            } else {

                $this->webhookLog(
                    '⚠️ Terminate — Client Not Found',
                    "Client was not found in wg-easy. Cleaning up database entry anyway.",
                    'orange',
                    [
                        ['name' => 'Client',     'value' => $clientName],
                        ['name' => 'Service ID', 'value' => (string) $service->id],
                    ]
                );

                \Log::warning("...");
            }

            $service->properties()->where('key', 'client_name')->delete();
            $service->status = 'cancelled';
            $service->save();

            $this->webhookLog(
                '🔴 VPN Terminated',
                "VPN client has been deleted.",
                'red',
                [
                    ['name' => 'Client',     'value' => $clientName],
                    ['name' => 'Service ID', 'value' => (string) $service->id],
                ]
            );

            return "VPN deleted: {$clientName}";

        } catch (\Exception $e) {

            $this->webhookLog(
                '❌ Terminate Failed',
                "An error occurred while deleting the VPN.",
                'red',
                [
                    ['name' => 'Client',     'value' => $clientName],
                    ['name' => 'Service ID', 'value' => (string) $service->id],
                    ['name' => 'Error',      'value' => $e->getMessage(), 'inline' => false],
                ]
            );

            return "Error deleting VPN: " . $e->getMessage();
        }
    }

    public function testConfig(): bool|string
    {
        try {
            $this->request('/api/client', 'GET');

            $this->webhookLog(
                '🔧 Config Test',
                'Connection to wg-easy tested successfully.',
                'green'
            );

            return true;
        } catch (\Exception $e) {

            $this->webhookLog(
                '❌ Config Test Failed',
                'Could not connect to wg-easy.',
                'red',
                [['name' => 'Error', 'value' => $e->getMessage(), 'inline' => false]]
            );

            return $e->getMessage();
        }
    }


    public function getActions(Service $service)
    {
        $clientName = $this->getClientName($service);
        if (!$clientName || !$this->findClient($clientName)) return [];

        return [
            ['type' => 'view', 'name' => 'overview', 'label' => 'Overview'],
        ];
    }


    public function getQrCode($serviceId)
    {
        try {
            $service = Service::findOrFail($serviceId);
            $clientName = $this->getClientName($service);
            
            if (!$clientName) {
                return response()->json(['error' => 'Client not found'], 404);
            }

            $client = $this->findClient($clientName);
            
            if (!$client) {
                return response()->json(['error' => 'Client not found in WireGuard'], 404);
            }

            $qr = $this->requestRaw("/api/client/{$client['id']}/qrcode.svg", 'GET');

            return response($qr, 200)
                ->header('Content-Type', 'image/svg+xml')
                ->header('Cache-Control', 'no-cache');
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }


    private function toggleClient($serviceId, string $action, string $message)
    {
        $service = Service::findOrFail($serviceId);
        $clientName = $this->getClientName($service) ?? abort(404, "Client name not found");
        $client = $this->findClient($clientName) ?? throw new \Exception("Client not found");

        $this->request("/api/client/{$client['id']}/{$action}", 'POST');

        $this->webhookLog(
            $message,
            "VPN client toggled via API.",
            $color,
            [
                ['name' => 'Client',     'value' => $clientName],
                ['name' => 'Service ID', 'value' => (string) $service->id],
                ['name' => 'Action',     'value' => $action],
            ]
        );

        return response()->json(['message' => $message]);
    }


    public function apiSuspend($serviceId)
    {
        return $this->toggleClient($serviceId, 'disable', "🟠 VPN suspended");
    }


    public function apiUnsuspend($serviceId)
    {
        return $this->toggleClient($serviceId, 'enable', "🔵 VPN unsuspended");
    }


    public function apiRecreate($serviceId)
    {
        $service = Service::findOrFail($serviceId);
        $clientName = $this->getClientName($service) ?? abort(404, "Client not found");
        $client = $this->findClient($clientName);

        if ($client) $this->request("/api/client/{$client['id']}", 'DELETE');

        $settings = ['client_prefix' => explode($service->id, $clientName)[0] ?? 'wg'];

        $this->webhookLog(
            '🔄 VPN Recreated',
            "VPN client has been recreated via API.",
            'blue',
            [
                ['name' => 'Client',     'value' => $clientName],
                ['name' => 'Service ID', 'value' => (string) $service->id],
            ]
        );

        return response()->json(['message' => $this->createServer($service, $settings, [])]);
    }


    public function getStats($serviceId)
    {
        try {
            $service = Service::findOrFail($serviceId);
            $clientName = $this->getClientName($service);
            
            if (!$clientName) {
                return response()->json(['error' => 'Client not found'], 404);
            }

            $clients = $this->request('/api/client', 'GET');
            $client = collect($clients)->firstWhere('name', $clientName);
            
            if (!$client) {
                return response()->json(['error' => 'Client not found'], 404);
            }

            $download = $client['transferRx'] ?? $client['transfer_rx'] ?? $client['receivedBytes'] ?? 0;
            $upload = $client['transferTx'] ?? $client['transfer_tx'] ?? $client['sentBytes'] ?? 0;

            return response()->json([
                'download' => $download,
                'upload' => $upload,
                'raw_client' => $client
            ]);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }


    public function getView(Service $service, $settings, $properties, $view)
    {
        $clientName = $properties['client_name'] ?? 'Unknown';
        $vpnEnabled = false;

        try {
            $client = $this->findClient($clientName);
            $vpnEnabled = $client['enabled'] ?? false;
        } catch (\Exception $e) {}

        return view('servers.wgeasy::' . $view, compact('clientName', 'service', 'vpnEnabled'));
    }

    
    public function downloadConfiguration($serviceId)
    {
        $service = Service::findOrFail($serviceId);
        $clientName = $this->getClientName($service) ?? abort(404, "Client not found");
        $client = $this->findClient($clientName) ?? abort(404, "Client not found");

        $config = $this->requestRaw("/api/client/{$client['id']}/configuration", 'GET');

        return response($config, 200)
            ->header('Content-Type', 'application/octet-stream')
            ->header('Content-Disposition', "attachment; filename=\"{$clientName}.conf\"");
    }
}