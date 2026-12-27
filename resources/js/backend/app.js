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

require('./crew-incoming');
