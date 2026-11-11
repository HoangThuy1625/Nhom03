<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Thông tin sinh viên trả về cho frontend, bọc trong { "data": ... }.
 * Chỉ liệt kê các trường cần thiết; không trả password, remember_token, role hay thông tin cá nhân khác.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'email' => $this->email,
        ];
    }
}
