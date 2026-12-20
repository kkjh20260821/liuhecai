<script setup>
import { computed } from 'vue'
import OrderList from '../components/OrderList.vue'
import SalesSidebar from '../components/SalesSidebar.vue'
import { salesDirectory } from '../state/salespeople'
const people=computed(()=>salesDirectory.items)
</script>
<template><div class="sales-page statistics-page"><SalesSidebar /><main class="sales-workspace statistics-workspace"><OrderList :people="people" scope-filter /></main></div></template>
