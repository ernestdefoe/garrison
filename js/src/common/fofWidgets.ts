import { extend } from 'flarum/common/extend';

/**
 * fof/forum-widgets-core, shared by the forum (which renders the widgets) and
 * the admin (whose layout editor places them).
 *
 * 🚨 OPT-IN. FoF shows any registered widget that no saved layout mentions, in
 * its default section, so a widget registered only on the forum side appeared
 * in a right-hand column on every forum with FoF installed, even one whose
 * layout had no widgets at all, and FoF's editor could not take it out (the
 * same bug as Cadence's, Discuss d/39992/14). Now a widget shows only once the
 * admin has dragged it into a section and saved; until then it waits in the
 * editor's list of available widgets.
 */

/** The parts of an app object FoF's widgets add. */
export interface WidgetsApp {
  widgets?: {
    config?: { instances?: Array<{ id?: string } | null> };
    widgets: Array<{ extension: string }>;
  };
}

export interface EditorWidget {
  key: string;
  icon: string;
  title: () => unknown;
  placement?: string;
}

/** A module of fof/forum-widgets-core, at runtime — never a build-time import. */
// `any`: FoF publishes no types for these classes, and Garrison extends them.
export function fof(path: string): any {
  const mod = flarum?.reg?.get('fof-forum-widgets-core', path);

  return mod?.default ?? mod;
}

export function hasFofWidgets(): boolean {
  return !!flarum?.extensions && 'fof-forum-widgets-core' in flarum.extensions;
}

/** Whether the saved layout places this widget in a section. */
export function placed(app: WidgetsApp, extension: string, key: string): boolean {
  return (app.widgets?.config?.instances || []).some((i) => i?.id === `${extension}:${key}`);
}

/**
 * Offer the widgets to FoF's layout editor, which lists only widgets
 * registered on the admin side too. Registered as the editor opens; a widget
 * no saved layout places goes in the editor's list of available widgets, not
 * into a section — FoF would otherwise draw it placed, while the forum rightly
 * shows nothing until it is saved.
 */
export function registerEditorWidgets(app: WidgetsApp, extension: string, widgets: EditorWidget[]): void {
  const Widgets = fof('common/extend/Widgets');
  const WidgetEditor = fof('admin/components/WidgetEditor');
  if (!Widgets || !WidgetEditor) return;

  extend(WidgetEditor.prototype as { oninit: () => void }, 'oninit', function (this: unknown) {
    const manager = app.widgets;
    if (!manager) return;

    if (!manager.widgets.some((w) => w.extension === extension)) {
      const add = new Widgets();
      widgets.forEach((w, position) =>
        add.add({
          key: w.key,
          component: { component: () => null },
          title: w.title,
          icon: w.icon,
          isDisabled: false,
          isUnique: true,
          placement: w.placement || 'end',
          position,
        })
      );
      add.extend(app, extension);
    }

    const editor = this as { config?: { disabled?: string[]; instances?: Array<{ id?: string } | null> } };
    const config = editor.config || {};
    const disabled: string[] = config.disabled || [];
    const unplaced = widgets
      .map((w) => `${extension}:${w.key}`)
      .filter((id) => !disabled.includes(id) && !(config.instances || []).some((i) => i?.id === id));
    config.disabled = [...disabled, ...unplaced];
  });
}
