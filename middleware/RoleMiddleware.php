<?php

class RoleMiddleware
{
    private array $allowedRoles;

    /**
     * Pass in the roles that are allowed to access the route
     * e.g. new RoleMiddleware(['admin', 'dev'])
     */
    public function __construct(array $allowedRoles)
    {
        $this->allowedRoles = $allowedRoles;
    }

    public function handle(Request $request): void
    {
        // AuthMiddleware must run first — $request->user must exist
        if (!$request->user) {
            Response::unauthorized('Not authenticated.');
        }

        $userRole = $request->user['role'];

        // The auth cookie is shared by every subdomain, so also make sure the
        // browser is calling from a site that is meant to use this endpoint.
        $sites = $this->allowedSites();
        if ($sites !== null && !DomainResolver::originIsOneOf($sites)) {
            Response::forbidden('This resource is not available from this site.');
        }

        // dev role can access everything — always passes
        if ($userRole === Constants::ROLE_DEV) {
            return;
        }

        if (!in_array($userRole, $this->allowedRoles, true)) {
            Response::forbidden('You do not have permission to access this resource.');
        }
    }

    /**
     * Which sites may call this route, worked out from the roles it allows:
     *   admin / dev only routes   -> admin.* and dev.*
     *   routes open to organizers -> app.*, admin.* and dev.*
     *   routes open to attendees  -> no site restriction
     */
    private function allowedSites(): ?array
    {
        if (in_array(Constants::ROLE_ATTENDEE, $this->allowedRoles, true)) {
            return null;
        }

        if (in_array(Constants::ROLE_ORGANIZER, $this->allowedRoles, true)) {
            return ['app', 'admin', 'dev'];
        }

        return ['admin', 'dev'];
    }
}