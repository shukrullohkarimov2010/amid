import './bootstrap';
import './ai-chart';
import './ai-widgets';
import './chat-markdown';
import './chat-voice-input';
import './chat-panel-state';
import './keyboard-state';
import './page-widgets';

import Alpine from 'alpinejs';
import { registerUi } from './ui';
import { registerDbAccess } from './db-access';

window.Alpine = Alpine;

registerUi(Alpine);
registerDbAccess(Alpine);

Alpine.start();
