<?php

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

use SoftminalB2B\Registration\Fields\FieldTypeRegistry;

/**
 * Renders a saved form schema to storefront HTML by dispatching each field to
 * its FieldTypeRegistry handler's render() — no switch. This is the single
 * renderer behind both the admin live-preview (so the builder shows the real
 * output) and, from Phase 4, the storefront form itself.
 *
 * Layout follows the schema's rows/columns; conditional fields carry a
 * data-attribute the small client toggler reads, so show/hide is defined once
 * (mirrors ConditionalEvaluator server-side).
 */
class FormRenderer
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $opts   values, errors, previewing(bool)
     */
    /**
     * A standalone, self-contained form — used by the admin live preview.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $opts
     */
    public static function render(array $schema, array $opts = []): string
    {
        $out = '<div class="' . esc_attr(self::containerClass($schema)) . '">';
        $out .= '<form class="smb2b-register__form"' . (empty($opts['previewing']) ? '' : ' onsubmit="return false"') . '>';
        $out .= self::renderFields($schema, $opts);
        $out .= self::renderSubmit($schema, $opts);
        $out .= '</form></div>';

        return $out;
    }

    /**
     * The root class for the form. Label position is applied per field (each
     * field's effective position — its own override, else the form default), so
     * the root only needs the base class.
     *
     * @param array<string, mixed> $schema
     */
    public static function containerClass(array $schema): string
    {
        return 'smb2b-register';
    }

    /**
     * Just the rows of fields — the storefront `<form>` composes these with the
     * core account fields (name/email), honeypot and nonce around them.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $opts
     */
    public static function renderFields(array $schema, array $opts = []): string
    {
        $values = isset($opts['values']) && is_array($opts['values']) ? $opts['values'] : [];
        $rows = isset($schema['rows']) && is_array($schema['rows']) ? $schema['rows'] : [];

        // The form-wide default; each field may override it.
        $globalPos = (string) ($schema['settings']['labelPosition'] ?? 'top');
        $globalPos = in_array($globalPos, ['top', 'left', 'hidden'], true) ? $globalPos : 'top';

        $out = '';

        foreach ($rows as $row) {
            $fields = isset($row['fields']) && is_array($row['fields']) ? $row['fields'] : [];

            if ($fields === []) {
                continue;
            }

            $multi = max(1, min(3, (int) ($row['columns'] ?? 1))) > 1;

            if ($multi) {
                $out .= '<div class="smb2b-register__row">';
            }

            foreach ($fields as $field) {
                $out .= self::renderField(is_array($field) ? $field : [], $values, $globalPos);
            }

            if ($multi) {
                $out .= '</div>';
            }
        }

        return $out;
    }

    /**
     * The submit button, honouring the builder's label + alignment. The
     * storefront prints this so what a merchant designs is what applicants get.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $opts
     */
    public static function renderSubmit(array $schema, array $opts = []): string
    {
        $align = (string) ($schema['settings']['submitAlign'] ?? 'left');
        $align = in_array($align, ['left', 'center', 'right', 'full'], true) ? $align : 'left';
        $alignClass = $align !== 'left' ? ' smb2b-register__actions--' . $align : '';

        $previewing = !empty($opts['previewing']);
        $attrs = $previewing ? ' disabled' : ' name="smb2b_register_submit" value="1"';

        return '<div class="smb2b-register__actions' . $alignClass . '">'
            . '<button type="submit"' . $attrs . '>' . esc_html(self::submitLabel($schema)) . '</button>'
            . '</div>';
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $values
     * @param string               $globalPos the form default label position
     */
    private static function renderField(array $field, array $values, string $globalPos = 'top'): string
    {
        $type = (string) ($field['type'] ?? '');
        $handler = FieldTypeRegistry::get($type);

        if ($handler === null) {
            return '';
        }

        $key = (string) ($field['key'] ?? '');
        $value = $key !== '' && array_key_exists($key, $values) ? $values[$key] : ($field['default'] ?? '');
        $control = $handler->render($field, $value);

        // Layout-only + self-labelling (consent) types carry no separate label,
        // so they opt out of the label column / hide behaviour (--plain).
        if (!$handler->isInput()) {
            return '<div class="smb2b-register__field smb2b-register__field--plain"' . self::conditionalAttrs($field) . '>' . $control . '</div>';
        }

        if ($type === 'consent') {
            return '<div class="smb2b-register__field smb2b-register__field--plain"' . self::conditionalAttrs($field)
                . '>' . $control . self::help($field) . '</div>';
        }

        $required = !empty($field['required']);
        $label = (string) ($field['label'] ?? '');
        $name = 'smb2b_' . $key;

        // Effective label position: the field's own setting overrides the form
        // default; anything unset/invalid inherits.
        $pos = (string) ($field['labelPosition'] ?? '');
        if (!in_array($pos, ['top', 'left', 'hidden'], true)) {
            $pos = $globalPos;
        }
        $posClass = $pos === 'left'
            ? ' smb2b-register__field--labels-left'
            : ($pos === 'hidden' ? ' smb2b-register__field--labels-hidden' : '');

        return '<div class="smb2b-register__field' . ($required ? ' smb2b-register__field--required' : '') . $posClass . '"'
            . self::conditionalAttrs($field) . '>'
            . '<label for="' . esc_attr($name) . '">' . esc_html($label) . '</label>'
            . $control
            . self::help($field)
            . '</div>';
    }

    /** @param array<string, mixed> $field */
    private static function help(array $field): string
    {
        $help = (string) ($field['help'] ?? '');

        if ($help === '') {
            return '';
        }

        // id is referenced by the control's aria-describedby (see AbstractField).
        $id = 'smb2b_' . (string) ($field['key'] ?? '') . '_help';

        return '<span class="smb2b-register__help" id="' . esc_attr($id) . '">' . esc_html($help) . '</span>';
    }

    /**
     * Emit the conditional rule set as a data attribute the client toggler reads,
     * plus the initial hidden state (a "show" rule starts hidden until matched).
     *
     * @param array<string, mixed> $field
     */
    private static function conditionalAttrs(array $field): string
    {
        $cond = isset($field['conditional']) && is_array($field['conditional']) ? $field['conditional'] : null;

        if ($cond === null || empty($cond['enabled']) || empty($cond['rules'])) {
            return '';
        }

        $payload = [
            'action' => ($cond['action'] ?? 'show') === 'hide' ? 'hide' : 'show',
            'match'  => ($cond['match'] ?? 'all') === 'any' ? 'any' : 'all',
            'rules'  => array_values(array_filter((array) $cond['rules'], 'is_array')),
        ];

        $json = wp_json_encode($payload);
        $hiddenInitially = $payload['action'] === 'show';

        return ' data-smb2b-cond="' . esc_attr($json) . '"'
            . ($hiddenInitially ? ' hidden' : '');
    }

    /** @param array<string, mixed> $schema */
    private static function submitLabel(array $schema): string
    {
        $label = $schema['settings']['submitLabel'] ?? '';

        return $label !== '' ? (string) $label : __('Create account', 'softminal-b2b-wholesale-for-woocommerce');
    }

    /**
     * The vanilla-JS conditional toggler — no framework, no dependency. Reads
     * every [data-smb2b-cond] field, watches the fields its rules reference, and
     * shows/hides via the `hidden` attribute. Mirrors ConditionalEvaluator so
     * the rules behave the same on the client as on the server. Returned as a
     * string so the preview iframe and (Phase 4) the storefront can print it.
     */
    public static function conditionalJs(): string
    {
        return <<<'JS'
(function(){
  function valueOf(name){
    var els=document.querySelectorAll('[name="smb2b_'+name+'"],[name="smb2b_'+name+'[]"]');
    if(!els.length)return '';
    var first=els[0];
    if(first.type==='checkbox'||first.type==='radio'){
      var vals=[];els.forEach(function(e){if(e.checked)vals.push(e.value);});
      return els.length>1?vals:(vals[0]||'');
    }
    return first.value;
  }
  function isEmpty(v){return Array.isArray(v)?v.length===0:(v===''||v==null);}
  function evalRule(r){
    var a=valueOf(r.field), exp=(r.value==null?'':String(r.value));
    var as=Array.isArray(a)?a:[a==null?'':String(a)];
    switch(r.op){
      case 'is':return as.indexOf(exp)!==-1;
      case 'not':return as.indexOf(exp)===-1;
      case 'contains':return as.some(function(x){return String(x).toLowerCase().indexOf(exp.toLowerCase())!==-1;});
      case 'gt':return !isNaN(parseFloat(a))&&!isNaN(parseFloat(exp))&&parseFloat(a)>parseFloat(exp);
      case 'lt':return !isNaN(parseFloat(a))&&!isNaN(parseFloat(exp))&&parseFloat(a)<parseFloat(exp);
      case 'empty':return isEmpty(a);
      case 'not_empty':return !isEmpty(a);
    }
    return false;
  }
  function evalCond(c){
    var rules=c.rules||[];if(!rules.length)return true;
    if(c.match==='any')return rules.some(evalRule);
    return rules.every(evalRule);
  }
  var fields=[].slice.call(document.querySelectorAll('[data-smb2b-cond]'));
  function apply(){
    fields.forEach(function(el){
      var c;try{c=JSON.parse(el.getAttribute('data-smb2b-cond'));}catch(e){return;}
      var matched=evalCond(c);
      var visible=c.action==='hide'?!matched:matched;
      el.hidden=!visible;
    });
  }
  document.addEventListener('input',apply,true);
  document.addEventListener('change',apply,true);
  apply();
})();
JS;
    }
}
