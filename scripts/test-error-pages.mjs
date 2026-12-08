// Pages d'erreur : textes, actions et illustration selon le code d'erreur. Rendu SSR réel de Pages/Error.vue.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import { parse, compileScript } from '@vue/compiler-sfc';
import { createSSRApp, defineComponent, h } from 'vue';
import { renderToString } from '@vue/server-renderer';
import ts from 'typescript';

const root = fileURLToPath(new URL('../resources/js/', import.meta.url));
const require = createRequire(import.meta.url);
const empty = defineComponent({ setup: () => () => null });
const icons = new Proxy({}, { get: () => empty });

function component(relative) {
    const path = resolve(root, relative);
    const { descriptor, errors } = parse(readFileSync(path, 'utf8'));
    assert.deepEqual(errors, []);
    const script = compileScript(descriptor, { id: relative, inlineTemplate: true, templateOptions: { ssr: true } });
    const compiled = ts.transpileModule(script.content, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    }).outputText;
    const module = { exports: {} };
    vm.runInNewContext(compiled, {
        exports: module.exports, URL,
        require(name) {
            if (name === 'vue' || name === 'vue/server-renderer') return require(name);
            if (name === 'lucide-vue-next') return icons;
            if (name === '@inertiajs/vue3') return {
                Head: defineComponent({ props: ['title'], setup: props => () => h('title', props.title) }),
                Link: defineComponent({ props: ['href'], setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()) }),
            };
            if (name.endsWith('EquitabWordmark.vue')) return { __esModule: true, default: empty };
            if (name.endsWith('.svg?raw')) return { __esModule: true, default: readFileSync(resolve(dirname(path), name.replace(/\?raw$/, '')), 'utf8') };
            throw new Error(`Unexpected dependency: ${name}`);
        },
    });
    return module.exports.default;
}

const render = async status => {
    const app = createSSRApp(component('Pages/Error.vue'), { status });
    app.config.warnHandler = (message) => { throw new Error(message); };
    return (await renderToString(app)).replace(/[  ]/g, ' ');
};

test('404 : il manque une part, avec accueil, services et page précédente', async () => {
    const html = await render(404);
    assert.ok(html.includes('<title>Erreur 404</title>'));
    assert.match(html, /Il manque <em[^>]*>une part\.<\/em>/);
    assert.match(html, /href="\/"[^>]*>Retour à l’accueil/);
    assert.match(html, /href="\/services"[^>]*>Voir les services/);
    assert.ok(html.includes('Page précédente'));
    assert.ok(html.includes('id="e4-scene"'), 'Illustration de la part manquante');
    assert.doesNotMatch(html, /Réessayer/);
});

test('500 : petit pépin, réessayer en premier, aucune promesse de notification', async () => {
    const html = await render(500);
    assert.match(html, /Un petit pépin <em[^>]*>de notre côté\.<\/em>/);
    assert.ok(html.indexOf('Réessayer') < html.indexOf('Retour à l’accueil'), 'Réessayer est l’action principale');
    assert.ok(html.includes('support@equitab.ca'));
    assert.ok(html.includes('id="e5-scene"'), 'Illustration des parts sorties de leur place');
    assert.doesNotMatch(html, /notifi/i);
});

test('503 et codes inconnus : maintenance, ou le message de la 500', async () => {
    assert.match(await render(503), /On peaufine <em[^>]*>Equitab\.<\/em>/);
    assert.match(await render(418), /Un petit pépin/);
});

test('l’illustration est décorative et sans logo', async () => {
    for (const status of [403, 404, 419, 500, 503]) {
        const html = await render(status);
        assert.match(html, /<div class="[^"]*error-art[^"]*"[^>]*aria-hidden="true"/);
        assert.doesNotMatch(html, /<img\b|Images\/services/);
    }
});

test('les animations s’arrêtent si l’appareil demande moins de mouvement', () => {
    const source = readFileSync(resolve(root, 'Pages/Error.vue'), 'utf8');
    const motion = source.indexOf('@media (prefers-reduced-motion: no-preference)');
    assert.ok(motion > 0);
    for (const rule of ['animation: error-bob', 'animation: error-bob-tilt', 'animation: error-twinkle', 'translate: calc(var(--px)']) {
        assert.ok(source.indexOf(rule) > motion, `${rule} doit être dans le bloc no-preference`);
    }
});
