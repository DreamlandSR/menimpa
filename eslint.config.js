import js from '@eslint/js';
import prettier from '@vue/eslint-config-prettier';
import { defineConfigWithVueTs, vueTsConfigs } from '@vue/eslint-config-typescript';
import vue from 'eslint-plugin-vue';

export default defineConfigWithVueTs(
    {
        ignores: ['vendor', 'node_modules', 'public', 'bootstrap/ssr', 'storage', 'vision', 'coverage'],
    },
    js.configs.recommended,
    vue.configs['flat/recommended'],
    vueTsConfigs.recommended,
    {
        rules: {
            'vue/multi-word-component-names': 'off',
        },
    },
    prettier,
);
