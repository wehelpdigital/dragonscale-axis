<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array
     */
    protected $except = [
        // Schedule-manager is an AJAX-heavy admin tool: dragging/moving
        // activities fires rapid POSTs, and a session-id regeneration (e.g.
        // Laravel silently re-authenticating via the remember-me cookie) can
        // leave the page holding a token that no longer matches the session,
        // producing spurious 419s mid-workflow. These endpoints are all behind
        // `auth`, so the session still gates them; we drop the extra CSRF check
        // here so moving activities never fails with "CSRF token mismatch".
        'anisenso-schedule-manager-*',

        // The 20-second admin heartbeat. It is a background timestamp write
        // behind `auth`, so the session still gates it and there is nothing to
        // forge - a CSRF "attack" here could only update a clock the attacker
        // cannot read. Left in, it was by far the largest source of 419s in the
        // log (over 1,500), and each one fired the global handler below, which
        // reloads the page. That is what made an idle tab throw the user back
        // to the login screen roughly every twenty seconds.
        'admin-heartbeat',

        // Lead Finder's public unsubscribe endpoint. Gmail/Yahoo's one-click
        // unsubscribe (RFC 8058) POSTs here from their servers with no session and
        // no token; the random per-send token in the URL is the only key, and the
        // only thing it can do is stop emails to that one person.
        'outreach-unsubscribe',

        // The Mailbox's inbound mail webhook: posted by a mail provider, guarded by
        // a shared secret compared with hash_equals. Its route's withoutMiddleware()
        // names ValidateCsrfToken, which this class does not extend, so it never
        // took effect. /mailbox-webhook since 2026-12-23; the old Lead Finder path
        // stays for providers set up before.
        'mailbox-webhook',
        'outreach-inbox-webhook',

        // Email flows' public unsubscribe (TouristGuide.ph, Salpakan Generals): the same one-click
        // POST from the mail providers; the email's random token is the only key.
        'mail-unsubscribe',
    ];
}
