// Navigateurs intégrés (Facebook, Instagram...) : Google y refuse la connexion.
// Les pages d'inscription et de connexion remplacent alors le bouton Google
// par une explication et un bouton « Copier le lien ». Rendu SSR réel des composants.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import { parse, compileScript } from '@vue/compiler-sfc';
import { createSSRApp, defineComponent, h, reactive } from 'vue';
import { renderToString } from '@vue/server-renderer';
import ts from 'typescript';

const root = fileURLToPath(new URL('../resources/js/', import.meta.url));
const require = createRequire(import.meta.url);
const empty = defineComponent({ setup: () => () => null });
const passThrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });
const icons = new Proxy({}, { get: () => empty });
const route = (name, params) => `/${name}${params ? `?${new URLSearchParams(params)}` : ''}`;

function component(relative, { setupOnly = false, globals = {} } = {}) {
    const path = resolve(root, relative);
    const { descriptor, errors } = parse(readFileSync(path, 'utf8'));
    assert.deepEqual(errors, []);
    const script = compileScript(descriptor, { id: relative, inlineTemplate: !setupOnly, templateOptions: { ssr: true } });
    const compiled = ts.transpileModule(script.content, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    }).outputText;
    const module = { exports: {} };
    vm.runInNewContext(compiled, {
        exports: module.exports, route, URL, ...globals,
        require(name) {
            if (name === 'vue' || name === 'vue/server-renderer') return require(name);
            if (name === 'lucide-vue-next') return icons;
            if (name === '@inertiajs/vue3') return {
                Head: defineComponent({ props: ['title'], setup: props => () => h('title', props.title) }),
                Link: defineComponent({ props: ['href'], setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()) }),
                usePage: () => ({ props: { market: { country: 'CA', countries: [] } } }),
                useForm: data => reactive({ ...data, errors: {}, processing: false, post() {}, reset() {} }),
            };
            if (/\/AuthExperienceLayout\.vue$/.test(name)) return { __esModule: true, default: passThrough };
            if (/\/(CountryField|EquitabWordmark|EquitabStory)\.vue$/.test(name)) return { __esModule: true, default: empty };
            if (name.endsWith('.vue')) {
                const child = name.startsWith('@/') ? name.slice(2) : resolve(dirname(path), name);
                return { __esModule: true, default: component(child) };
            }
            throw new Error(`Unexpected dependency: ${name}`);
        },
    });
    return module.exports.default;
}

async function render(path, props) {
    const app = createSSRApp(component(path), props);
    app.config.warnHandler = (message) => { throw new Error(message); };
    app.config.globalProperties.route = route; // Comme Ziggy dans l'application.
    return (await renderToString(app)).replace(/[  ]/g, ' ');
}

test('inscription dans le navigateur Facebook : explication au lieu du bouton Google', async () => {
    const html = await render('Pages/Auth/Register.vue', { embeddedBrowser: true });
    assert.ok(html.includes('Connexion Google indisponible ici'));
    assert.match(html, /Créez votre compte\s+avec votre courriel <span[^>]*>ci-dessous<\/span>/);
    assert.ok(html.includes('Safari ou Chrome'));
    assert.ok(html.includes('Copier le lien'));
    assert.doesNotMatch(html, /S'inscrire avec Google|S&#39;inscrire avec Google|auth\.social\.redirect|ou continuer avec/);
    // Le formulaire par courriel reste disponible.
    assert.ok(html.includes('id="registration-form"') && html.includes('Créer mon compte'));
});

test('inscription dans un vrai navigateur : le bouton Google reste là', async () => {
    for (const embeddedBrowser of [false, undefined]) {
        const html = await render('Pages/Auth/Register.vue', { embeddedBrowser });
        assert.match(html, /href="\/auth\.social\.redirect\?provider=google&amp;country=CA"/);
        assert.match(html, /inscrire avec Google/);
        assert.doesNotMatch(html, /Connexion Google indisponible/);
    }
});

test('connexion dans le navigateur Facebook : explication au lieu du bouton Google', async () => {
    const html = await render('Pages/Auth/Login.vue', { canResetPassword: true, embeddedBrowser: true });
    assert.match(html, /Connectez-vous\s+avec votre courriel <span[^>]*>ci-dessous<\/span>/);
    assert.ok(html.includes('Copier le lien'));
    assert.doesNotMatch(html, /Continuer avec Google|auth\.social\.redirect|ou avec votre courriel/);
    assert.ok(html.includes('id="login-form"'));
});

test('connexion dans un vrai navigateur : le bouton Google reste là', async () => {
    const html = await render('Pages/Auth/Login.vue', { canResetPassword: true, embeddedBrowser: false });
    assert.ok(html.includes('Continuer avec Google'));
    assert.doesNotMatch(html, /Connexion Google indisponible/);
});

test('« Copier le lien » copie l’adresse sans fbclid, ou l’affiche si le presse-papiers est refusé', async () => {
    const window = { location: { origin: 'https://equitab.ca', pathname: '/register', href: 'https://equitab.ca/register?fbclid=abc123' } };
    const copiedTexts = [];
    const accepting = component('Components/Experience/EmbeddedBrowserNotice.vue', {
        setupOnly: true,
        globals: { window, navigator: { clipboard: { writeText: async text => { copiedTexts.push(text); } } } },
    });
    const ok = accepting.setup({ action: 'register' }, { expose() {} });
    await ok.copyLink();
    assert.deepEqual(copiedTexts, ['https://equitab.ca/register']);
    assert.equal(ok.copied.value ?? ok.copied, true);
    assert.equal(ok.manualUrl.value ?? ok.manualUrl, '');

    const refusing = component('Components/Experience/EmbeddedBrowserNotice.vue', {
        setupOnly: true,
        globals: { window, navigator: { clipboard: { writeText: async () => { throw new Error('NotAllowedError'); } } } },
    });
    const refused = refusing.setup({ action: 'register' }, { expose() {} });
    await refused.copyLink();
    assert.equal(refused.copied.value ?? refused.copied, false);
    assert.equal(refused.manualUrl.value ?? refused.manualUrl, 'https://equitab.ca/register');
});
