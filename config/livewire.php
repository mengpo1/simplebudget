<?php

/*
 * Only what differs from the defaults of the package, which are merged under this file.
 *
 * Livewire serves the build of its script that never evaluates a text as code: the Content-Security-Policy
 * of the application (App\Http\Middleware\SetSecurityHeaders) forbids it. What a view writes in a wire: or
 * Alpine attribute must therefore stay what that build reads: a method call with plain arguments, $set(...),
 * $event.target.value, a property and its members — no global object (Object, JSON, window...), no arrow
 * function, no template literal. Any change of a view is to be tried in a browser, under the policy.
 */
return [

    'csp_safe' => true,

];
