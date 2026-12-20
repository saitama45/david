import { router } from '@inertiajs/vue3';

// Writes the open tab into the address with an ordinary visit to the same page, so the page opens on
// that tab again when it is rebuilt: a browser refresh, or the entity switcher, which rebuilds the
// page under the other entity.
//
// history.replaceState alone does not last. Inertia rewrites the address from its own copy of the
// page before every visit (the layout's 30-second poll included), so a tab written that way is gone
// by the time the entity is switched. The page's own state is kept by the visit.
export const keepTabInAddress = (tab, defaultTab) => {
    const url = new URL(window.location.href);

    if (tab === defaultTab) url.searchParams.delete('tab');
    else url.searchParams.set('tab', tab);

    router.get(url.pathname + url.search, {}, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
};
