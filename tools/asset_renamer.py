#!/usr/bin/env python3
import os
import re

ASSET_MAP = {
    # JS
    'admin-panel.js': 'admin.js',
    'user-panel.js': 'user.js',
    'user-sidebar.js': 'sidebar.js',
    'swal-init.js': 'swal.js',
    'chortke-loader.js': 'loader.js',
    'security-utils.js': 'security.js',
    'advanced-fingerprint.js': 'fingerprint.js',
    'ads-wizard.js': 'wizard.js',
    'banner-carousel.js': 'carousel.js',
    'behavioral-captcha.js': 'captcha.js',
    'youtube-task.js': 'youtube.js',
    'seo-scroll.js': 'scroll.js',
    'seo-tracker.js': 'tracker.js',
    
    # CSS
    'ads-wizard.css': 'wizard.css',
    'user-social-tasks.css': 'tasks.css'
}

def rearchitect_asset_names(apply: bool = False):
    """FIX-CH38: ریشه از محل اسکریپت محاسبه می‌شود (portable)؛ پیش‌فرض dry-run؛
    collision با مقصد fatal است (بدون بازنویسی بی‌صدا). اجرای واقعی با apply=True/--apply."""
    print("🚀 Re-architecting Asset Filenames to Single-Word Token Standard and Updating Views...\n")

    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

    # 1) Rename actual files
    js_dir = os.path.join(root, 'public', 'assets', 'js')
    css_dir = os.path.join(root, 'public', 'assets', 'css')

    for old_name, new_name in ASSET_MAP.items():
        base = js_dir if old_name.endswith('.js') else css_dir
        old_path = os.path.join(base, old_name)
        new_path = os.path.join(base, new_name)

        if os.path.exists(old_path):
            if os.path.exists(new_path):
                raise SystemExit(f"FIX-CH38: collision — {new_path} از قبل موجود است (exit 1).")
            if apply:
                os.rename(old_path, new_path)
                print(f"  [Renamed Asset] {old_name} -> {new_name}")
            else:
                print(f"  [DRY-RUN Would Rename] {old_name} -> {new_name}")

    if not apply:
        print("\n[DRY-RUN] هیچ تغییری اعمال نشد — اجرای واقعی با --apply.")

    # 2) Update all references in views
    views_dir = os.path.join(root, 'views')
    updated_files = 0
    
    for r, _, fs in os.walk(views_dir):
        for f in fs:
            if f.endswith('.php'):
                fpath = os.path.join(r, f)
                with open(fpath, 'r', encoding='utf-8', errors='ignore') as file:
                    content = file.read()
                    
                new_content = content
                for old_name, new_name in ASSET_MAP.items():
                    new_content = new_content.replace(old_name, new_name)
                    
                if new_content != content and apply:
                    updated_files += 1
                    with open(fpath, 'w', encoding='utf-8') as file:
                        file.write(new_content)
                        
    print(f"\n✅ Fully updated asset references across {updated_files} view files.")

if __name__ == '__main__':
    import sys
    rearchitect_asset_names(apply='--apply' in sys.argv)
