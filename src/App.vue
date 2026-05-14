<script setup></script>

<template>
  <div class="app-wrapper">
    <RouterView />
  </div>
</template>

<style scoped>
  .app-wrapper {
    display: flex;
    flex-direction: column;
    min-height: 100vh;
    background-color: teal;
  }

  main {
    flex: 1;
  }

  nav {
    display: flex;
    gap: 0;
    padding: 0 1rem;
  }
</style>
