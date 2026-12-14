<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinReplyRule;
use App\Models\LinkedinTemplate;
use App\Services\Linkedin\LinkedinMerge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** LinkedIn > Messages: the saved connect notes, messages and comment replies. */
class LinkedinTemplatesController extends LinkedinController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Messages');
        }
        $templates = LinkedinTemplate::active()->forUser($this->userId())->orderBy('kind')->orderBy('name')->get();

        return view('linkedin.messages', [
            'templates' => $templates,
            'fields' => LinkedinMerge::FIELDS,
            'kinds' => LinkedinTemplate::KINDS,
            'limits' => LinkedinTemplate::MAX_LENGTH,
        ]);
    }

    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'name' => 'required|string|max:120',
            'kind' => 'required|in:' . implode(',', array_keys(LinkedinTemplate::KINDS)),
            'body' => 'required|string|max:8000',
        ], [
            'name.required' => 'Give the message a name.',
            'body.required' => 'Write the message.',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }
        $kind = (string) $request->input('kind');
        $body = trim(str_replace("\r\n", "\n", (string) $request->input('body')));
        $longest = $this->longestRender($body);
        if ($longest > LinkedinTemplate::MAX_LENGTH[$kind]) {
            return $this->fail('With the sample values this comes to ' . $longest . ' characters; LinkedIn takes ' . LinkedinTemplate::MAX_LENGTH[$kind]
                . ' for a ' . strtolower(LinkedinTemplate::KINDS[$kind]) . '.');
        }

        $template = $request->filled('id')
            ? LinkedinTemplate::active()->forUser($this->userId())->find((int) $request->input('id'))
            : new LinkedinTemplate(['usersId' => $this->userId(), 'delete_status' => 'active']);
        if (! $template) {
            return $this->fail('Message not found.', 404);
        }
        $template->fill(['name' => trim((string) $request->input('name')), 'kind' => $kind, 'body' => $body])->save();

        return $this->json($template->only(['id', 'name', 'kind', 'body']), 'Message saved.');
    }

    public function delete(Request $request)
    {
        $template = LinkedinTemplate::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $template) {
            return $this->fail('Message not found.', 404);
        }
        // Saved notes and messages are used by flow steps (campaigns moved into flows on 2026-12-15).
        $used = collect();
        if (\App\Services\Linkedin\Flows\LinkedinFlows::installed()) {
            foreach (\App\Models\LinkedinFlow::active()->forUser($this->userId())->people()->get(['id', 'name', 'graph']) as $flow) {
                foreach (\App\Services\Linkedin\Flows\LinkedinFlowGraph::from($flow->graph)->nodes() as $node) {
                    if (in_array($node['kind'] ?? '', ['connect', 'message'], true) && (int) ($node['data']['templateId'] ?? 0) === (int) $template->id) {
                        $used->push($flow->name);
                        break;
                    }
                }
            }
        } else {
            $used = LinkedinCampaign::active()->forUser($this->userId())
                ->where(fn ($q) => $q->where('inviteTemplateId', $template->id)->orWhere('messageTemplateId', $template->id)->orWhere('followupTemplateId', $template->id))
                ->pluck('name');
        }
        if ($used->isNotEmpty()) {
            return $this->fail('This message is used by the flow' . ($used->count() === 1 ? '' : 's') . ': ' . $used->implode(', ') . '. Choose another message in that step first.');
        }
        $template->update(['delete_status' => 'deleted']);

        return $this->json(null, 'Message deleted.');
    }

    /** The text with sample values, three times (to show the variations). */
    public function preview(Request $request)
    {
        $body = (string) $request->input('body', '');
        $vars = LinkedinMerge::sample($this->settings());
        $samples = [];
        for ($i = 0; $i < 3; $i++) {
            $samples[] = LinkedinMerge::render($body, $vars);
        }

        return $this->json(['samples' => array_values(array_unique($samples)), 'longest' => $this->longestRender($body)]);
    }

    /** The longest text this template can come to with the sample values (variations tried). */
    private function longestRender(string $body): int
    {
        $vars = LinkedinMerge::sample($this->settings());
        $longest = 0;
        for ($i = 0; $i < 12; $i++) {
            $longest = max($longest, mb_strlen(LinkedinMerge::render($body, $vars)));
        }

        return $longest;
    }
}
