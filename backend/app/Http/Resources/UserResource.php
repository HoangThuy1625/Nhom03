<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Thông tin người dùng đang đăng nhập trả về cho frontend, bọc trong { "data": ... }.
 * Chỉ liệt kê các trường cần thiết: role ('student' | 'admin') để frontend điều hướng; quyền thật sự luôn
 * được kiểm tra ở backend. Không trả password, remember_token hay thông tin cá nhân khác.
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
            'role' => $this->role,
        ];
    }
}
