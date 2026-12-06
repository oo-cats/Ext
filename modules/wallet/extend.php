<?php

declare(strict_types=1);

use Flarum\Extend;
use Local\Ext\Wallet\WalletApi;

return [
    (new Extend\Frontend('forum'))
        ->route('/wallet', 'ext.wallet')
        ->route('/u/{username}/wallet', 'ext.wallet.profile')
        ->js(__DIR__.'/js/forum.js')
        ->css(__DIR__.'/resources/forum.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js'),
    (new Extend\Routes('api'))
        ->get('/ext/wallet/{resource:balances|transactions}', 'ext.wallet.read', WalletApi::class)
        ->get('/ext/wallet/{resource:transactions}/{id:[0-9]+}', 'ext.wallet.transaction', WalletApi::class)
        ->get('/ext/admin/wallet/{resource:currencies}', 'ext.wallet.currencies', WalletApi::class)
        ->post('/ext/admin/wallet/{resource:currencies}', 'ext.wallet.currency.create', WalletApi::class)
        ->patch('/ext/admin/wallet/{resource:currencies}/{id:[0-9]+}', 'ext.wallet.currency.edit', WalletApi::class),
];
