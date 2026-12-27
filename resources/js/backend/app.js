import Quill from 'quill';
// window.Popper = require('popper.js').default;
window.$ = window.jQuery = require('jquery');
window.Swal = require('sweetalert2');
window.Quill = Quill;


// Import all of CoreUI's JS
// import * as coreui from '@coreui/coreui'

// window.coreui = coreui

// require('@coreui/coreui/dist/js/coreui.bundle');

// Boilerplate

require('./livewire-plugins');
require('../plugins');

const crewBatches = document.getElementById('crew-batches');
if (crewBatches) {
    Promise.all([
        import('vue'),
        import('../frontend/components/user/booking/includes/IncomingOnlineOrders.vue')
    ]).then(([{ createApp }, { default: component }]) => {
        createApp(component, {
            baseUrl: crewBatches.dataset.baseUrl,
            csrf: crewBatches.dataset.csrf
        }).mount(crewBatches);
    }).catch((error) => {
        console.error('Unable to load batch controls.', error);
        crewBatches.textContent = 'Unable to load batch controls. Reload the page.';
    });
}
