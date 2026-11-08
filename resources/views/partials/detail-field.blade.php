<div class="detail-field">
    <div class="detail-field-label">{{ $field['label'] }}</div>
    <div class="detail-field-value">{{ is_array($field['value']) ? json_encode($field['value'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : (is_bool($field['value']) ? ($field['value'] ? 'Yes' : 'No') : $field['value']) }}</div>
</div>
