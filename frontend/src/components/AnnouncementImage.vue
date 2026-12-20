<script setup>
import { onUnmounted, ref, watch } from 'vue'
const props=defineProps({image:{type:Object,required:true},announcementId:String,admin:Boolean,manage:Boolean})
const source=ref(''),error=ref(''),zoom=ref(false),expanded=ref(false)
let controller,sequence=0,objectUrl=''
function clear(){if(objectUrl)URL.revokeObjectURL(objectUrl);objectUrl='';source.value='';zoom.value=false;expanded.value=false}
async function load(){
  const own=++sequence;controller?.abort();controller=new AbortController();clear();error.value=''
  try{
    if(props.image.data){source.value=`data:${props.image.contentType};base64,${props.image.data}`;return}
    const prefix=props.manage?'/api/admin/announcements':props.admin?'/api/admin/announcement-inbox':'/api/announcements'
    const response=await fetch(`${import.meta.env.VITE_API_BASE||''}${prefix}/${props.announcementId}/images/${props.image.id}`,{credentials:'include',cache:'no-store',signal:controller.signal})
    if(!response.ok)throw new Error('图片无法加载，公告可能已撤回或当前账号无权查看')
    if(!['image/png','image/jpeg'].includes(response.headers.get('content-type')?.split(';')[0]))throw new Error('图片格式不正确')
    const blob=await response.blob()
    if(!blob.size||blob.size>5242880)throw new Error('图片大小不正确')
    if(own!==sequence)return
    objectUrl=URL.createObjectURL(blob);source.value=objectUrl
  }catch(e){if(own===sequence&&e.name!=='AbortError')error.value=e.message}
}
watch(()=>[props.announcementId,props.image.id,props.image.data,props.admin,props.manage],load,{immediate:true})
onUnmounted(()=>{sequence++;controller?.abort();clear()})
</script>
<template>
  <div class="announcement-image">
    <button v-if="source" class="image-open" :aria-label="`放大${manage?image.name:'公告图片'}`" @click="expanded=true"><img :src="source" :alt="manage?image.name:'公告图片'"></button>
    <p v-else-if="error" role="alert">{{ error }} <button @click="load">重试图片</button></p><p v-else role="status">图片加载中…</p>
    <Teleport to="body"><div v-if="expanded" class="announcement-image-overlay" role="dialog" aria-modal="true" aria-label="公告图片预览" @click.self="expanded=false" @keydown.esc="expanded=false"><button autofocus aria-label="关闭图片预览" @click="expanded=false">×</button><div class="image-stage" @click="zoom=!zoom"><img :src="source" :alt="manage?image.name:'公告图片'" :class="{zoom}"></div></div></Teleport>
  </div>
</template>
<style scoped>
.announcement-image{margin:16px 0;white-space:normal}.announcement-image .image-open{display:block;padding:0;border:0;background:none;max-width:100%;cursor:zoom-in}.announcement-image img{display:block;max-width:100%;max-height:400px;object-fit:contain;border-radius:8px}.announcement-image p{color:#8a5060;font-size:13px}.announcement-image-overlay{position:fixed;inset:0;background:#102139ed;z-index:1400;display:grid;place-items:center;padding:36px}.announcement-image-overlay>button{position:absolute;right:16px;top:12px;border:0;background:transparent;color:white;font-size:30px}.image-stage{width:100%;height:100%;overflow:auto;display:flex;align-items:center;justify-content:center;cursor:zoom-in}.image-stage img{max-width:100%;max-height:100%;object-fit:contain}.image-stage img.zoom{max-width:none;max-height:none;align-self:flex-start}
</style>
