<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Address;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AddressController extends Controller
{
    private function rules(bool $partial = false): array
    {
        $r = $partial ? 'sometimes' : 'required';

        return [
            'label' => ['nullable', 'string', 'max:40'], 'first_name' => [$r, 'string', 'max:80'], 'last_name' => [$r, 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:32'], 'line1' => [$r, 'string', 'max:190'], 'line2' => ['nullable', 'string', 'max:190'],
            'city' => [$r, 'string', 'max:100'], 'region' => ['nullable', 'string', 'max:100'], 'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => [$r, 'string', 'size:2'], 'is_default_shipping' => ['sometimes', 'boolean'], 'is_default_billing' => ['sometimes', 'boolean'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $request->user()->addresses()->latest('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate($this->rules());
        $d['country'] = strtoupper($d['country']);
        $a = $request->user()->addresses()->create($d);
        $this->normaliseDefaults($request, $a);

        return response()->json(['data' => $a->fresh()], 201);
    }

    public function update(Request $request, Address $address): JsonResponse
    {
        abort_unless($address->user_id === $request->user()->id, 404);
        $d = $request->validate($this->rules(true));
        if (isset($d['country'])) {
            $d['country'] = strtoupper($d['country']);
        }
        $address->update($d);
        $this->normaliseDefaults($request, $address);

        return response()->json(['data' => $address->fresh()]);
    }

    public function destroy(Request $request, Address $address): JsonResponse
    {
        abort_unless($address->user_id === $request->user()->id, 404);
        $address->delete();

        return response()->json(['message' => 'Address deleted.']);
    }

    private function normaliseDefaults(Request $request, Address $a): void
    {
        if ($a->is_default_shipping) {
            $request->user()->addresses()->where('id', '!=', $a->id)->update(['is_default_shipping' => false]);
        }
        if ($a->is_default_billing) {
            $request->user()->addresses()->where('id', '!=', $a->id)->update(['is_default_billing' => false]);
        }
    }
}
