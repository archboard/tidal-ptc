<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SyncBrokerOrigins;
use App\Models\Tenant;
use App\Services\AuthBrokerRegistration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ClassLinkRedirectController extends Controller
{
    /**
     * Sends the browser to the auth broker (connects register the origin first); the purpose comes from the route default.
     */
    public function __invoke(Request $request, AuthBrokerRegistration $registration, string $purpose): RedirectResponse
    {
        $broker = config('services.auth_broker.url');

        abort_if(empty($broker), 404);

        if ($purpose === 'connect') {
            $tenant = Tenant::current();
            $license = $tenant?->license;

            $error = match (true) {
                blank($license) => __('Add your license key before connecting ClassLink.'),
                (bool) config('app.cloud') => $this->registerCloudOrigins($license, $tenant),
                default => $registration->register($license, $request->getSchemeAndHttpHost()),
            };

            if ($error) {
                return to_route('settings.tenant.edit')->with('error', $error);
            }
        }

        $nonce = Str::random(64);

        $request->session()->put([
            'classlink.nonce' => $nonce,
            'classlink.purpose' => $purpose,
        ]);

        $query = http_build_query([
            'origin' => $request->getSchemeAndHttpHost(),
            'nonce' => $nonce,
        ]);

        return redirect()->away(rtrim($broker, '/').'/'.config('services.auth_broker.app').'/classlink/start?'.$query);
    }

    /**
     * Pushes the tenant's origins to the broker now, so a missed or failed sync when the tenant was saved can't block the connect.
     *
     * @return string|null The user-facing error, or null when registered.
     */
    protected function registerCloudOrigins(string $license, Tenant $tenant): ?string
    {
        try {
            SyncBrokerOrigins::dispatchSync($license, $tenant->brokerOrigins(), []);
        } catch (ConnectionException) {
            return __('ClassLink registration failed: :reason', ['reason' => __('could not reach the auth broker')]);
        } catch (RequestException $e) {
            return __('ClassLink registration failed: :reason', ['reason' => Str::limit(trim($e->response->body()), 200)]);
        }

        return null;
    }
}
