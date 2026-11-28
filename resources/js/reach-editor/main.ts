import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import './assets/editor.css';

const app = createApp(App);
app.use(createPinia());
app.mount('#mc-editor-root');
