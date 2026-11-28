<?php

namespace App\Providers;

use App\Models\Gym;
use App\Models\GymClass;
use App\Models\Membership;
use App\Models\ClassBooking;
use App\Models\Enquiry;
use App\Models\Transaction;
use App\Models\Feedback;
use App\Models\Product;
use App\Models\SupportTicket;
use App\Models\User;
use App\Policies\EnquiryPolicy;
use App\Policies\GymPolicy;
use App\Policies\GymClassPolicy;
use App\Policies\MembershipPolicy;
use App\Policies\ClassBookingPolicy;
use App\Policies\TransactionPolicy;
use App\Policies\FeedbackPolicy;
use App\Policies\ProductPolicy;
use App\Policies\SupportTicketPolicy;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        Gym::class => GymPolicy::class,
        GymClass::class => GymClassPolicy::class,
        Membership::class => MembershipPolicy::class,
        ClassBooking::class => ClassBookingPolicy::class,
        Transaction::class => TransactionPolicy::class,
        Feedback::class => FeedbackPolicy::class,
        Product::class => ProductPolicy::class,
        SupportTicket::class => SupportTicketPolicy::class,
        Enquiry::class => EnquiryPolicy::class,
        User::class => UserPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();

        // Define gates for global permissions
        Gate::define('access-admin-panel', function ($user) {
            return $user->isSoftwareAdmin();
        });

        Gate::define('access-gym-dashboard', function ($user) {
            return $user->hasDashboardCapability('dashboard.view');
        });

        Gate::define('access-trainer-dashboard', function ($user) {
            return $user->hasDashboardCapability('dashboard.view');
        });

        Gate::define('manage-members', function ($user) {
            return $user->hasDashboardCapability('members.manage');
        });

        Gate::define('process-epos', function ($user) {
            return $user->hasDashboardCapability('finance.process');
        });

        Gate::define('view-finance', function ($user) {
            return $user->hasDashboardCapability('finance.view');
        });

        Gate::define('view-reports', function ($user) {
            return $user->hasDashboardCapability('reports.view');
        });

        Gate::define('manage-classes', function ($user) {
            return $user->hasDashboardCapability('classes.manage');
        });

        Gate::define('manage-products', function ($user) {
            return $user->hasDashboardCapability('finance.process');
        });

        Gate::define('manage-member-support', function ($user) {
            return $user->hasDashboardCapability('support.manage');
        });

        Gate::define('manage-staff-directory', function ($user) {
            return $user->hasDashboardCapability('staff.manage');
        });

        Gate::define('manage-settings-hub', function ($user) {
            return $user->hasDashboardCapability('settings.view');
        });

        Gate::define('manage-settings', function ($user) {
            return $user->hasDashboardCapability('settings.manage');
        });

        // Super admin bypass - software admins can do everything
        Gate::before(function ($user, $ability) {
            if ($user->isSoftwareAdmin()) {
                return true;
            }
        });
    }
}
