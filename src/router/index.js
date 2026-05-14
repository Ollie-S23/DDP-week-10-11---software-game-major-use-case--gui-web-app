import { createRouter, createWebHistory } from 'vue-router'
import details from '../components/details.vue'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    { path: '/', redirect: '/details' },
    { path: '/details', component: details },
  ],
})

export default router
