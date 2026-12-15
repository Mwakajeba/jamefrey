<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\Menu;
use Symfony\Component\HttpFoundation\Response;

class CheckMenuAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Skip check for guest users (they'll be redirected by auth middleware)
        if (!Auth::check()) {
            return $next($request);
        }

        $user = Auth::user();

        // Super-admin bypasses menu access check
        if ($user->hasRole('super-admin')) {
            return $next($request);
        }

        // Get current route name
        $route = $request->route();
        if (!$route) {
            return $next($request);
        }

        $routeName = $route->getName();

        if (!$routeName) {
            // If no route name, allow (might be a direct URL without named route)
            return $next($request);
        }

        // Auth / session setup routes must stay reachable after login even when
        // the user has no "Change Branch" menu permission assigned.
        $excludedRoutes = [
            'change-branch',
            'change-branch.submit',
            'change-branch.locations',
            'subscription.expired',
            'logout',
        ];

        if (in_array($routeName, $excludedRoutes, true)) {
            return $next($request);
        }

        // Get user's role IDs
        $userRoleIds = $user->roles->pluck('id')->toArray();

        if (empty($userRoleIds)) {
            // User has no roles, deny access
            abort(403, 'You do not have access to this menu.');
        }

        // Find menu(s) with this route
        $menus = Menu::where('route', $routeName)->get();

        // Child pages (e.g. accounting.chart-accounts.index) are often not themselves
        // menu rows. Fall back to any menu under the same route prefix/module so URL
        // bypass of hidden modules is still blocked.
        if ($menus->isEmpty() && str_contains($routeName, '.')) {
            $module = explode('.', $routeName)[0];
            $menus = Menu::where('route', 'like', $module.'.%')->get();

            // No menus registered for this module at all — allow (not a menu-gated area)
            if ($menus->isEmpty()) {
                return $next($request);
            }
        } elseif ($menus->isEmpty()) {
            // If no menu found for this route, allow access (route might not be in menu system)
            return $next($request);
        }

        // Check if user has permission to access any of these menus
        $hasAccess = false;
        foreach ($menus as $menu) {
            // If menu has no permission_name, skip permission check (backward compatibility)
            if (!$menu->permission_name) {
                // Fallback to old menu_role check
                $userMenuIds = DB::table('menu_role')
                    ->whereIn('role_id', $userRoleIds)
                    ->pluck('menu_id')
                    ->unique();
                
                if ($userMenuIds->contains($menu->id)) {
                    $hasAccess = true;
                    break;
                }
                
                // Check parent menu
                if ($menu->parent_id) {
                    $parentMenu = Menu::find($menu->parent_id);
                    if ($parentMenu && $userMenuIds->contains($parentMenu->id)) {
                        $hasAccess = true;
                        break;
                    }
                }
                continue;
            }
            
            // Check if user has permission to access this menu
            if ($user->can($menu->permission_name)) {
                $hasAccess = true;
                break;
            }
            
            // Also check parent menu permission if this is a child menu
            if ($menu->parent_id) {
                $parentMenu = Menu::find($menu->parent_id);
                if ($parentMenu && $parentMenu->permission_name && $user->can($parentMenu->permission_name)) {
                    $hasAccess = true;
                    break;
                }
            }
        }

        if (!$hasAccess) {
            abort(403, 'You do not have access to this menu. Please contact your administrator.');
        }

        return $next($request);
    }
}
