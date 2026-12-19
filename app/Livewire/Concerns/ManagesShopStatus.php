<?php

namespace App\Livewire\Concerns;

use App\Actions\DeleteShop;
use App\Actions\ShopLifecycle;
use App\Models\Shop;

/**
 * The admin shop page's account status card (App\Enums\ShopStatus): make
 * inactive or active, close or reopen, and, for a closed shop only, delete
 * for good. Expects a public Shop $shop and the Toasts concern.
 */
trait ManagesShopStatus
{
    public string $closeReason = '';

    public string $deleteConfirmName = '';

    public function makeInactive(): void
    {
        $this->changeStatus(fn () => ShopLifecycle::deactivate($this->shop, auth()->user()), 'is now inactive. Nobody there can sign in until you make it active again.');
    }

    public function makeActive(): void
    {
        $this->changeStatus(fn () => ShopLifecycle::activate($this->shop, auth()->user()), 'is active again. Its users can sign in.');
    }

    public function closeShop(): void
    {
        $this->validate(['closeReason' => ['nullable', 'string', 'max:500']]);

        $this->changeStatus(fn () => ShopLifecycle::close($this->shop, auth()->user(), $this->closeReason), 'is closed. Its users are signed out, its pages and connections are off, and any unpaid bill was cancelled. Reopen it any time.');
        $this->closeReason = '';
    }

    public function reopenShop(): void
    {
        $this->changeStatus(fn () => ShopLifecycle::reopen($this->shop, auth()->user()), 'is reopened. Everything it had switched on runs again.');
    }

    /** Permanent; DeleteShop checks the typed name, that the shop is closed, the admin and that a backup has succeeded recently. */
    public function deleteShop(): void
    {
        abort_unless(auth()->user()?->is_super_admin, 403);

        $name = $this->shop->name;

        try {
            $result = DeleteShop::handle($this->shop, $this->deleteConfirmName, auth()->user());
        } catch (\RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toastSuccess($name.' was deleted permanently ('.number_format(array_sum($result['tables'])).' records, '.$result['files'].' files). Its bills and payments are kept on the Payments page.');
        $this->redirectRoute('admin.dashboard', navigate: true);
    }

    protected function changeStatus(\Closure $change, string $done): void
    {
        abort_unless(auth()->user()?->is_super_admin, 403);

        try {
            $this->shop = $change();
        } catch (\RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toastSuccess($this->shop->name.' '.$done);
    }
}
