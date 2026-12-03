#!/usr/bin/env python3
import os
import re

def rearchitect_subassets():
    print("🚀 Running Sub-Assets Universal One-Word Token Normalizer (Purging all Hyphens and Underscores)...\n")
    
    import sys
    apply = '--apply' in sys.argv
    # FIX-CH38: root از محل اسکریپت — hardcoded مسیر نویسنده حذف شد
    base_dir = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'public', 'assets')
    renames = []
    
    # Locate all files in public/assets with hyphens or underscores
    for r, _, fs in os.walk(base_dir):
        for f in fs:
            if ('-' in f or '_' in f) and f.endswith(('.js', '.css')):
                fpath = os.path.join(r, f)
                # Remove all hyphens and underscores
                new_f = f.replace('-', '').replace('_', '')
                new_fpath = os.path.join(r, new_f)
                
                # FIX-CH38: collision = fatal (نه skip بی‌صدا)؛ پیش‌فرض dry-run
                if os.path.exists(new_fpath) and fpath != new_fpath:
                    raise SystemExit(f"FIX-CH38: collision — {new_fpath} موجود است (exit 1).")
                if apply:
                    os.rename(fpath, new_fpath)
                else:
                    print(f"  [DRY-RUN Would Rename] {f} -> {new_f}")
                    continue
                    
                    rel_old = os.path.relpath(fpath, base_dir)
                    rel_new = os.path.relpath(new_fpath, base_dir)
                    renames.append((f, new_f))
                    print(f"  [Normalized Filename] {f} -> {new_f}")

    # Update all references across the entire codebase (views, controllers, services)
    code_dirs = [os.path.join(root, 'views'), os.path.join(root, 'app')]
    updated_files = 0
    
    # Let's sort renames by longest first to avoid partial replacements
    sorted_renames = sorted(renames, key=lambda x: len(x[0]), reverse=True)
    
    for c_dir in code_dirs:
        for r, _, fs in os.walk(c_dir):
            for f in fs:
                if f.endswith('.php'):
                    fp = os.path.join(r, f)
                    with open(fp, 'r', encoding='utf-8', errors='ignore') as file:
                        content = file.read()
                        
                    new_content = content
                    for old_n, new_n in sorted_renames:
                        new_content = new_content.replace(old_n, new_n)
                        
                    if new_content != content:
                        updated_files += 1
                        with open(fp, 'w', encoding='utf-8') as file:
                            file.write(new_content)
                            
    print(f"\n✅ Successfully updated filename references across {updated_files} code and view files.")

if __name__ == '__main__':
    rearchitect_subassets()
