<?php

namespace App\Providers\Filament;

use App\Services\Menu\MenuService;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->brandName('DOST TV Yönetim Paneli')
            ->passwordReset()
            ->colors([
                'primary' => Color::Amber,
            ])
            ->homeUrl(fn (): string => \App\Filament\Resources\Programs\ProgramResource::getUrl('index'))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->navigationGroups([
                'Program ve Video Yönetimi',
                'İçerik Yönetimi',
                'Yayın Yönetimi',
                'Site Yönetimi',
                'Kullanıcılar',
                'Sistem',
            ])
            ->widgets([])
            ->userMenuItems([
                'profile' => \Filament\Navigation\MenuItem::make()
                    ->label('Hesabım')
                    ->url(fn (): string => \App\Filament\Pages\MyProfilePage::getUrl())
                    ->icon('heroicon-o-user-circle'),
            ])
            ->navigationItems($this->getTopHeaderNavigationItems())
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->registerErrorNotification(
                title: 'Oturum süresi doldu',
                body: 'Güvenlik nedeniyle oturumunuzun süresi doldu. Lütfen sayfayı yenileyip işleminizi tekrar deneyin.',
                statusCode: 419,
            )
            ->registerErrorNotification(
                title: 'Yetki hatası',
                body: 'Bu işlemi gerçekleştirmek için gerekli yetkiniz bulunmuyor.',
                statusCode: 403,
            )
            ->registerErrorNotification(
                title: 'Dosya boyutu çok büyük',
                body: 'Yüklemek istediğiniz dosya sunucu sınırını aşıyor. Lütfen daha küçük bir dosya deneyin.',
                statusCode: 413,
            )
            ->registerErrorNotification(
                title: 'İşlem tamamlanamadı',
                body: 'Sayfa güncellenirken beklenmeyen bir sorun oluştu. Lütfen sayfayı yenileyip tekrar deneyin.',
            );
    }

    protected function getTopHeaderNavigationItems(): array
    {
        return [];
    }
}
