import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { ipAllowlist } from './vite/ipAllowlist'

export default defineConfig({
  // Only this machine and ALLOWED_IPS may load the dev server (same list as nginx)
  plugins: [vue(), ipAllowlist()],
  define: {
    // vue-i18n esm-bundler feature flags (app uses the Composition API only)
    __VUE_I18N_FULL_INSTALL__: true,
    __VUE_I18N_LEGACY_API__: false,
    __INTLIFY_PROD_DEVTOOLS__: false
  },
  build: {
    rolldownOptions: {
      output: {
        // The framework (needed by every page) in its own long-lived chunk: a release only changes
        // the app chunks, so returning visitors keep it cached. UI kit components are left to the
        // default splitting, so each lazy page still loads only the ones it uses.
        codeSplitting: {
          groups: [{ name: 'vendor-vue', test: /node_modules[\\/](@vue|vue|vue-router|pinia|vue-i18n|@intlify)[\\/]/ }]
        }
      }
    }
  },
  server: {
    host: '0.0.0.0',
    port: Number(process.env.VITE_PORT) || 5173
  }
})
