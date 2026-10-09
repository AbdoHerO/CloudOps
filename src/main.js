import { createApp, h } from 'vue';
import { createRouter, createWebHistory, RouterLink, RouterView, useRoute } from 'vue-router';

const Home = { render: () => h('h1', 'vue-home') };
const About = { render: () => h('h1', 'vue-about') };
const Product = { setup() { const route = useRoute(); return () => h('h1', 'product:' + route.params.id); } };

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', component: Home },
    { path: '/about', component: About },
    { path: '/products/:id', component: Product },
  ],
});

const App = {
  render: () => h('div', [
    h('nav', [h(RouterLink, { to: '/' }, () => 'Home'), ' ', h(RouterLink, { to: '/about' }, () => 'About')]),
    h(RouterView),
  ]),
};

createApp(App).use(router).mount('#app');
