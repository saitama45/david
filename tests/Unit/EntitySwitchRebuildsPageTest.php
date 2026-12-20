<?php

/**
 * Switching the entity must rebuild the open page. An Inertia POST keeps the page's own state by
 * default, so a settings form filled from the page's data went on showing the previous entity's
 * values after the switch, and saving it wrote them into the entity switched to (Wastage Settings
 * showed TC's "No approval" under another entity, 2026-12-21). Nothing fails when the option is
 * taken away, which is what this guards.
 */
it('rebuilds the page when the entity is switched', function () {
    $switcher = file_get_contents(dirname(__DIR__, 2).'/resources/js/components/EntitySwitcher.vue');

    expect($switcher)->toContain('"/entity/switch"');
    expect(preg_match('/preserveState:\s*["\']errors["\']/', $switcher))->toBe(1);
});

/**
 * A tab kept with history.replaceState alone is lost before the switch is even sent: Inertia
 * rewrites the address from its own copy of the page before every visit. Pages that reopen on a tab
 * must put it in the address with keepTabInAddress().
 */
it('keeps a settings page tab in the address with a visit, not with replaceState alone', function () {
    $root = dirname(__DIR__, 2).'/resources/js';

    foreach (['Pages/MonthEndSchedule/Index.vue', 'Pages/SidebarManagement/Index.vue'] as $page) {
        $source = file_get_contents($root.'/'.$page);

        expect($source)->toContain('keepTabInAddress(tab,');
        expect($source)->not->toContain('history.replaceState');
    }

    $helper = file_get_contents($root.'/lib/tabInAddress.js');

    expect($helper)->toContain('router.get(');
    expect(preg_match('/preserveState:\s*true/', $helper))->toBe(1);
});
