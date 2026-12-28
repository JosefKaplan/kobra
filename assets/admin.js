import './scss/admin.scss';
import 'bootstrap-icons/font/bootstrap-icons.css';
import '@fortawesome/fontawesome-free/css/fontawesome.min.css';
import '@fortawesome/fontawesome-free/css/solid.min.css';
import '@contributte/datagrid/dist/datagrid-full.css';
import '@contributte/datagrid/dist/datagrid-full.js';
import 'bootstrap/js/dist/alert';
import netteForms from 'nette-forms';

import {initRichText} from './admin/richtext.js';
import {initImageUploads} from './admin/image-upload.js';
import {initMasonry} from './admin/masonry.js';
import {initColumnWidths} from './admin/columns.js';
import {initComponentOrder} from './admin/component-order.js';

netteForms.initOnLoad();
initRichText();
initImageUploads();
initMasonry();
initColumnWidths();
initComponentOrder();
