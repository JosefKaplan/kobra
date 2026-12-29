import './scss/front.scss';
import 'bootstrap-icons/font/bootstrap-icons.css';
import 'bootstrap/js/dist/collapse';
import 'bootstrap/js/dist/dropdown';
import 'bootstrap/js/dist/alert';
import 'bootstrap/js/dist/modal';
import netteForms from 'nette-forms';
import { initKobraLogos } from './front/kobra-logo';
import { initMasonryBooks } from './front/masonry';
import { initSiteMenu } from './front/site-menu';

netteForms.initOnLoad();
initMasonryBooks();
initSiteMenu();
// last: the animation library fails in older browsers (Safari before 15.4), which must not take the rest down with it
initKobraLogos();
