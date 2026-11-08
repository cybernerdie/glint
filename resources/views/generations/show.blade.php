@extends('glint::layout')

@section('page-title', $generation->name ?: 'Generation')

@section('breadcrumb')
    <span class="topbar-sep">/</span>
    <a href="{{ route('glint.generations.index') }}" class="breadcrumb-link">Generations</a>
    <span class="topbar-sep">/</span>
    <span class="breadcrumb-current">{{ $generation->name ?: substr($generation->id, 0, 12).'…' }}</span>
@endsection

@section('content')

    <div class="hero">
        <div class="hero-title-row">
            <div class="hero-title">{{ $generation->name ?: 'Generation' }}</div>
            @include('glint::partials.status-badge', ['status' => $generation->status])
            @if($details->operation)
                <span class="badge badge-neutral">{{ $details->operation }}</span>
            @endif
            @if($generation->is_streaming)
                <span class="badge badge-running">streaming</span>
            @endif
        </div>
        <div class="hero-id">{{ $generation->id }}</div>
    </div>

    <div class="stat-strip">
        <div class="stat">
            <div class="stat-label">Model</div>
            <div class="stat-value" title="{{ $generation->model }}">{{ $generation->model }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Provider</div>
            <div class="stat-value">{{ $generation->provider }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Duration</div>
            <div class="stat-value">{{ $generation->duration_ms !== null ? number_format($generation->duration_ms).'ms' : '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Cost</div>
            <div class="stat-value is-cost">{{ $generation->cost_usd !== null ? '$'.number_format($generation->cost_usd, 6) : '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Started</div>
            <div class="stat-value">{{ $generation->started_at?->format('M j, H:i:s') ?? '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Ended</div>
            <div class="stat-value">{{ $generation->ended_at?->format('M j, H:i:s') ?? '—' }}</div>
        </div>
    </div>

    <div class="stat-strip">
        <div class="stat">
            <div class="stat-label">Prompt Tokens</div>
            <div class="stat-value">{{ $generation->prompt_tokens !== null ? number_format($generation->prompt_tokens) : '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Completion Tokens</div>
            <div class="stat-value">{{ $generation->completion_tokens !== null ? number_format($generation->completion_tokens) : '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Total Tokens</div>
            <div class="stat-value">{{ $generation->total_tokens !== null ? number_format($generation->total_tokens) : '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Temperature</div>
            <div class="stat-value">{{ $generation->temperature ?? '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Max Tokens</div>
            <div class="stat-value">{{ $generation->max_tokens !== null ? number_format($generation->max_tokens) : '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Top P</div>
            <div class="stat-value">{{ $generation->top_p ?? '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Finish Reason</div>
            <div class="stat-value">{{ $generation->finish_reason ?? '—' }}</div>
        </div>
        <div class="stat">
            <div class="stat-label">Streaming</div>
            <div class="stat-value">{{ $generation->is_streaming ? 'Yes' : 'No' }}</div>
        </div>
    </div>

    @if($generation->trace_id)
        <div style="margin-bottom:16px">
            <a href="{{ route('glint.traces.show', $generation->trace_id) }}" class="btn btn-ghost btn-sm">
                <svg fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" style="width:13px;height:13px">
                    <path stroke-linecap="round" stroke-linejoin="round"
                          d="M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.129.166 2.27.293 3.423.379.35.026.67.21.865.501L12 21l2.755-4.133a1.14 1.14 0 01.865-.501 48.172 48.172 0 003.423-.379c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0012 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018z"/>
                </svg>
                View parent trace
                <span style="font-family:var(--font-mono);font-size:11px;color:var(--text-3)">{{ substr($generation->trace_id, 0, 12) }}&hellip;</span>
            </a>
        </div>
    @endif

    @if($generation->error_message)
        <div class="error-card">
            <div class="error-card-header">
                <svg fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="width:13px;height:13px;color:var(--error-text);flex-shrink:0">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
                </svg>
                <span class="error-card-title">Error</span>
            </div>
            <div class="error-body">
                @if($details->errorClass)
                    <strong>{{ $details->errorClass }}</strong><br>
                @endif
                {{ $generation->error_message }}
            </div>
        </div>
    @endif

    @if($details->usage !== [])
        <details class="detail-section">
            <summary class="detail-section-header">
                <span class="detail-section-title">Token detail</span>
                <span class="detail-section-meta">{{ count($details->usage) }} metrics</span>
            </summary>
            <div class="detail-section-body">
                <div class="detail-metrics">
                    @foreach($details->usage as $metric)
                        <div class="detail-metric">
                            <div class="stat-label">{{ $metric['label'] }}</div>
                            <div class="stat-value">{{ $metric['value'] }}</div>
                        </div>
                    @endforeach
                </div>
            </div>
        </details>
    @endif

    @if($details->request !== [] || $details->messages !== [])
        <details class="detail-section">
            <summary class="detail-section-header">
                <span class="detail-section-title">Request</span>
                <span class="detail-section-meta">{{ count($details->messages) }} {{ \Illuminate\Support\Str::plural('message', count($details->messages)) }}</span>
            </summary>
            <div class="detail-section-body">
                @if($details->messages !== [])
                    <div class="detail-messages">
                        <div class="detail-messages-title">Input messages</div>
                        @foreach($details->messages as $message)
                            <div class="detail-message">
                                <span class="detail-role">{{ $message['role'] }}</span>
                                <div class="detail-message-content">{{ $message['content'] }}</div>
                            </div>
                        @endforeach
                    </div>
                @endif
                @foreach($details->request as $field)
                    @include('glint::partials.detail-field', ['field' => $field])
                @endforeach
            </div>
        </details>
    @endif

    @if($details->steps !== [])
        <details class="detail-section">
            <summary class="detail-section-header">
                <span class="detail-section-title">Model steps</span>
                <span class="detail-section-meta">{{ count($details->steps) }} {{ \Illuminate\Support\Str::plural('step', count($details->steps)) }}</span>
            </summary>
            <div class="detail-section-body">
                @foreach($details->steps as $step)
                    <details class="detail-step">
                        <summary class="detail-step-header">
                            <span class="detail-step-number">{{ $step['number'] }}</span>
                            <span class="detail-step-model" title="{{ $step['provider'] }} / {{ $step['model'] }}">{{ $step['provider'] }} / {{ $step['model'] }}</span>
                            @if($step['promptTokens'] !== null || $step['completionTokens'] !== null)
                                <span class="detail-step-tokens">{{ $step['promptTokens'] ?? '—' }} in · {{ $step['completionTokens'] ?? '—' }} out</span>
                            @endif
                            <span class="badge badge-neutral">{{ $step['finishReason'] }}</span>
                        </summary>
                        <div class="detail-step-body">
                            @if($step['usage'] !== [])
                                <div class="detail-step-usage">
                                    @foreach($step['usage'] as $metric)
                                        <span><strong>{{ $metric['value'] }}</strong> {{ $metric['label'] }}</span>
                                    @endforeach
                                </div>
                            @endif
                            @foreach($step['tools'] as $tool)
                                <div class="detail-tool">
                                    <div class="detail-tool-name">{{ $tool['name'] }}</div>
                                    @if($tool['arguments'] !== null)
                                        <div class="detail-tool-row"><span>Arguments</span><div>{{ $tool['arguments'] }}</div></div>
                                    @endif
                                    @if($tool['result'] !== null)
                                        <div class="detail-tool-row"><span>Result</span><div>{{ $tool['result'] }}</div></div>
                                    @endif
                                </div>
                            @endforeach
                            @if($step['text'] !== null)
                                <div class="detail-tool">
                                    <div class="detail-tool-name">Model output</div>
                                    <div class="detail-tool-text">{{ $step['text'] }}</div>
                                </div>
                            @endif
                            @foreach($step['fields'] as $field)
                                @include('glint::partials.detail-field', ['field' => $field])
                            @endforeach
                        </div>
                    </details>
                @endforeach
            </div>
        </details>
    @endif

    @if($details->output || $details->response !== [])
        <details class="detail-section" open>
            <summary class="detail-section-header"><span class="detail-section-title">Response</span></summary>
            <div class="detail-section-body">
                @if($details->output)
                    <div class="code-card">
                        <div class="code-header">
                            <span class="code-label">Final output</span>
                            @include('glint::partials.copy-button')
                        </div>
                        <div class="code-body">{{ $details->output }}</div>
                    </div>
                @endif
                @foreach($details->response as $field)
                    @include('glint::partials.detail-field', ['field' => $field])
                @endforeach
            </div>
        </details>
    @endif

    @if($details->diagnostics !== [])
        <details class="detail-section">
            <summary class="detail-section-header"><span class="detail-section-title">Diagnostics</span></summary>
            <div class="detail-section-body">
                @foreach($details->diagnostics as $field)
                    @include('glint::partials.detail-field', ['field' => $field])
                @endforeach
            </div>
        </details>
    @endif

    @if($details->other !== [])
        <details class="detail-section">
            <summary class="detail-section-header"><span class="detail-section-title">Additional details</span></summary>
            <div class="detail-section-body">
                @foreach($details->other as $field)
                    @include('glint::partials.detail-field', ['field' => $field])
                @endforeach
            </div>
        </details>
    @endif

    @if(!empty($generation->metadata))
        <details class="detail-section detail-raw">
            <summary class="detail-section-header"><span class="detail-section-title">Raw metadata</span></summary>
            <div class="detail-section-body">
                <div class="code-body">{{ json_encode($generation->metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</div>
            </div>
        </details>
    @endif

@endsection
