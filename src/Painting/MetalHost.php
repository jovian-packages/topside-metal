<?php

namespace Jovian\Graphics\Metal\Painting;

use NSView;
use CALayer;
use NSWindow;
use TypeError;
use ValueError;
use AppKitException;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\NativeHandleKind;

/**
 * The layer a native handle leads to, for the bridge on the window's side and the painter where it
 * runs to find the same one.
 */
final class MetalHost
{
    /**
     * The layer a window, a view or a layer handle leads to, or why there is none: another kind of
     * handle, a view with no layer, or AppKit refusing the call on this thread.
     *
     * @return array{0: CALayer|null, 1: string|null} the layer, or null and the reason
     */
    public static function layer(NativeHandle $handle): array
    {
        try {
            $layer = match ($handle->kind) {
                NativeHandleKind::COCOA_LAYER => CALayer::fromPointer($handle->address),
                NativeHandleKind::COCOA_VIEW => NSView::fromPointer($handle->address)->layer(),
                NativeHandleKind::COCOA_WINDOW => NSWindow::fromPointer($handle->address)->contentView()?->layer(),
                default => null,
            };
            $reason = match (true) {
                !in_array($handle->kind, [NativeHandleKind::COCOA_LAYER, NativeHandleKind::COCOA_VIEW, NativeHandleKind::COCOA_WINDOW], true) => "Metal draws on a Cocoa layer, view or window, not a {$handle->kind->name} handle",
                is_null($layer) => "the {$handle->kind->name} handle's view has no layer",
                default => null,
            };
        } catch (AppKitException|TypeError|ValueError $exception) {
            $layer = null;
            $reason = $exception->getMessage();
        }

        return [$layer, $reason];
    }
}
