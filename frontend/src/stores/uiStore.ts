import { ref } from 'vue';
import { defineStore } from 'pinia';

export const useUiStore = defineStore('ui', () => {
  const sidebarOpenMobile = ref(false);
  const commandFinderOpen = ref(false);
  const appearanceOpen = ref(false);

  function toggleMobileSidebar(value?: boolean) {
    sidebarOpenMobile.value = value ?? !sidebarOpenMobile.value;
  }

  function openCommandFinder() {
    commandFinderOpen.value = true;
  }

  function closeCommandFinder() {
    commandFinderOpen.value = false;
  }

  function toggleAppearanceModal(value?: boolean) {
    appearanceOpen.value = value ?? !appearanceOpen.value;
  }

  return {
    sidebarOpenMobile,
    commandFinderOpen,
    appearanceOpen,
    toggleMobileSidebar,
    openCommandFinder,
    closeCommandFinder,
    toggleAppearanceModal,
  };
});
